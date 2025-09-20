<?php
// index.php
include 'config.php';
include 'prix.php';

$message = $_GET['message'] ?? '';
$error = $_GET['error'] ?? '';

// --- GESTION DE L'ENREGISTREMENT D'UN PAIEMENT ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_payment') {
    $client_id = intval($_POST['client']);
    $montant_verse = floatval($_POST['montant_verse']);

    if ($client_id == 0) {
        $error = "Veuillez sélectionner un client.";
    } else {
        $stmt = $conn->prepare("UPDATE clients SET solde_total = solde_total - ? WHERE id = ?");
        $stmt->bind_param("di", $montant_verse, $client_id);
        if ($stmt->execute()) {
            if ($montant_verse < 0) {
                $message = "Crédit de " . number_format(abs($montant_verse), 2) . " € annulé avec succès pour le client.";
            } else {
                $message = "Paiement de " . number_format($montant_verse, 2) . " € enregistré avec succès pour le client.";
            }
        } else {
            $error = "Erreur lors de l'enregistrement du paiement : " . $stmt->error;
        }
        $stmt->close();
    }
}

// --- GESTION DE L'ENREGISTREMENT DE LA VENTE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_sale') {
    $client_id = intval($_POST['client']);
    $nouveau_client = trim($_POST['nouveau_client']);
    $type_rongeur = $conn->real_escape_string($_POST['type_rongeur']);
    $taille = $conn->real_escape_string($_POST['taille']);
    $quantite_vendue = intval($_POST['quantite_vendue']);
    $montant_verse = floatval($_POST['montant_verse']);
    
    // NOUVEAU : Récupération de la date du formulaire
    $date_vente = $_POST['date_vente'];
    // On combine la date du formulaire avec l'heure actuelle
    $date_heure_vente = $date_vente . ' ' . date('H:i:s');

    if (!isset($prices[$type_rongeur][$taille])) {
        $error = "Erreur: Le prix pour ce type de rongeur/taille n'est pas défini.";
    } else {
        if ($client_id == 0 && !empty($nouveau_client)) {
            $stmt = $conn->prepare("INSERT INTO clients (nom_client) VALUES (?)");
            $stmt->bind_param("s", $nouveau_client);
            if ($stmt->execute()) {
                $client_id = $stmt->insert_id;
            } else {
                $error = "Erreur lors de la création du client: " . $stmt->error;
            }
            $stmt->close();
        } elseif ($client_id == 0) {
            $error = "Veuillez sélectionner un client ou en créer un nouveau.";
        }

        if (empty($error)) {
            $prix_unitaire = $prices[$type_rongeur][$taille];
            $montant_total_vente = $prix_unitaire * $quantite_vendue;
            $solde_vente = $montant_total_vente - $montant_verse;

            $stmt = $conn->prepare("SELECT solde_total FROM clients WHERE id = ?");
            $stmt->bind_param("i", $client_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $client = $result->fetch_assoc();
            $solde_precedent = $client['solde_total'];
            $stmt->close();

            $nouveau_solde_total = $solde_precedent + $solde_vente;

            $stmt = $conn->prepare("UPDATE clients SET solde_total = ? WHERE id = ?");
            $stmt->bind_param("di", $nouveau_solde_total, $client_id);
            if ($stmt->execute()) {
                $solde_vente_display = ($solde_vente < 0) ? "Solde de " . number_format(abs($solde_vente), 2) . " €" : "Déficit de " . number_format($solde_vente, 2) . " €";
                $nouveau_solde_display = ($nouveau_solde_total < 0) ? "Solde total de " . number_format(abs($nouveau_solde_total), 2) . " €" : "Déficit total de " . number_format($nouveau_solde_total, 2) . " €";
                
                $message = "Vente enregistrée avec succès ! " . $solde_vente_display . ". Nouveau solde total pour le client : " . $nouveau_solde_display;

                $sql_vente = "INSERT INTO ventes (client_id, type_rongeur, taille, quantite_vendue, prix_unitaire, montant_total, montant_verse, solde_restant, date_vente) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt_vente = $conn->prepare($sql_vente);
                $stmt_vente->bind_param("issiddiss", $client_id, $type_rongeur, $taille, $quantite_vendue, $prix_unitaire, $montant_total_vente, $montant_verse, $solde_vente, $date_heure_vente);
                $stmt_vente->execute();
                $stmt_vente->close();
            } else {
                $error = "Erreur lors de la mise à jour du solde client: " . $stmt->error;
            }
            $stmt->close();
        }
    }
}

// --- GESTION DE LA SUPPRESSION ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    if (isset($_POST['password']) && $_POST['password'] === DELETE_PASSWORD) {
        $id_vente = intval($_POST['id_vente']);
        
        $stmt_fetch = $conn->prepare("SELECT client_id, solde_restant FROM ventes WHERE id = ?");
        $stmt_fetch->bind_param("i", $id_vente);
        $stmt_fetch->execute();
        $result = $stmt_fetch->get_result();
        $sale_to_delete = $result->fetch_assoc();
        $stmt_fetch->close();
        
        if ($sale_to_delete) {
            $client_id_to_update = $sale_to_delete['client_id'];
            $solde_a_retirer = $sale_to_delete['solde_restant'];
            
            $sql = "DELETE FROM ventes WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id_vente);
            
            if ($stmt->execute()) {
                $stmt_update_solde = $conn->prepare("UPDATE clients SET solde_total = solde_total - ? WHERE id = ?");
                $stmt_update_solde->bind_param("di", $solde_a_retirer, $client_id_to_update);
                $stmt_update_solde->execute();
                $stmt_update_solde->close();
                
                $message = "Vente #{$id_vente} supprimée avec succès et solde client mis à jour.";
            } else {
                $error = "Erreur lors de la suppression de la vente : " . $stmt->error;
            }
            $stmt->close();
        } else {
            $error = "Erreur: Vente non trouvée.";
        }
    } else {
        $error = "Mot de passe incorrect. Suppression refusée.";
    }
}

// --- CALCUL DU SOLDE GLOBAL ACTUEL ---
$stmt_global = $conn->prepare("SELECT SUM(solde_total) AS total_balance FROM clients");
$stmt_global->execute();
$result_global = $stmt_global->get_result();
$global_balance_data = $result_global->fetch_assoc();
$global_balance = $global_balance_data['total_balance'] ?? 0;

// Format for display
if ($global_balance > 0) {
    $global_balance_display = "Déficit total: " . number_format($global_balance, 2) . " €";
    $global_balance_class = "deficit-color";
} else {
    $global_balance_display = "Solde total: " . number_format(abs($global_balance), 2) . " €";
    $global_balance_class = "credit-color";
}
$stmt_global->close();


// Récupération des données pour l'affichage
$clients_result = $conn->query("SELECT id, nom_client, solde_total FROM clients ORDER BY nom_client ASC");
$clients_result_for_payment = $conn->query("SELECT id, nom_client, solde_total FROM clients ORDER BY nom_client ASC");

// Modification du code PHP pour grouper les commandes par jour
$sales_result = $conn->query("SELECT v.*, c.nom_client FROM ventes v JOIN clients c ON v.client_id = c.id ORDER BY date_vente DESC");
$sales_by_day = [];
$client_balances = [];

if ($sales_result->num_rows > 0) {
    while ($row = $sales_result->fetch_assoc()) {
        $date = date('Y-m-d', strtotime($row['date_vente']));
        if (!isset($sales_by_day[$date])) {
            $sales_by_day[$date] = [];
        }
        $sales_by_day[$date][] = $row;
    }
}

// Récupération des données pour le graphique
$graph_data_query = $conn->query("SELECT type_rongeur, SUM(montant_total) AS total_revenue FROM ventes GROUP BY type_rongeur");
$graph_data = [];
while ($row = $graph_data_query->fetch_assoc()) {
    $graph_data[] = $row;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des ventes de rongeurs</title>
    <link rel="stylesheet" href="style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        /* Ajout du style pour le tableau */
        .collapsible-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
        }

        .collapsible-table th, .collapsible-table td {
            padding: 8px;
            text-align: left;
            border-bottom: 1px solid #ddd;
        }

        .collapsible-table thead th {
            background-color: #f2f2f2;
        }

        .collapsible-table summary {
            font-size: 1.2em;
            font-weight: bold;
            cursor: pointer;
            padding: 10px 0;
        }
    </style>
</head>
<body>

<div class="container">
    <h1 style="text-align: center;">Gestion des ventes de rongeurs</h1>
    <div class="global-balance <?= $global_balance_class ?>">
        <p><?= $global_balance_display ?></p>
    </div>
    
    <?php if (!empty($message)): ?>
        <p class="success-message"><?= htmlspecialchars($message) ?></p>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <p class="error-message"><?= htmlspecialchars($error) ?></p>
    <?php endif; ?>

    <h2>Vue d'ensemble des ventes par rongeur</h2>
    <div class="chart-container">
        <canvas id="salesChart"></canvas>
    </div>

    <h2>Enregistrer une nouvelle vente</h2>
    <form action="index.php" method="POST">
        <input type="hidden" name="action" value="add_sale">
        
        <label for="client">Client existant :</label>
        <select name="client" id="client">
            <option value="0">--- Sélectionner un client ---</option>
            <?php
                $clients_result->data_seek(0);
                while($client = $clients_result->fetch_assoc()): ?>
                <?php
                    $solde_display = ($client['solde_total'] < 0) ? "Solde de " . number_format(abs($client['solde_total']), 2) . " €" : "Déficit de " . number_format($client['solde_total'], 2) . " €";
                ?>
                <option value="<?= $client['id'] ?>"><?= htmlspecialchars($client['nom_client']) ?> (<?= $solde_display ?>)</option>
            <?php endwhile; ?>
        </select>
        
        <label for="nouveau_client">Ou nouveau client (si non listé) :</label>
        <input type="text" name="nouveau_client" id="nouveau_client" placeholder="Nom du nouveau client">
        
        <label for="date_vente">Date de la vente :</label>
        <input type="date" name="date_vente" id="date_vente" value="<?= date('Y-m-d') ?>" required>

        <label for="type_rongeur">Type de rongeur :</label>
        <select name="type_rongeur" id="type_rongeur">
            <option value="rat">Rat</option>
            <option value="souris">Souris</option>
            <option value="mastomys">Mastomys</option>
        </select>
        
        <label for="taille">Taille :</label>
        <select name="taille" id="taille"></select>
        
        <label for="quantite_vendue">Quantité vendue :</label>
        <input type="number" name="quantite_vendue" id="quantite_vendue" min="1" required>
        
        <label for="montant_verse">Somme versée par l'acheteur (€) :</label>
        <input type="number" step="0.01" name="montant_verse" id="montant_verse" required>

        <button type="submit">Enregistrer la vente</button>
    </form>
    
    <div class="reset-section">
        <h2>Réinitialisation de la base de données</h2>
        <p>Attention : Cette action efface **définitivement** toutes les ventes et tous les clients. Cette action est irréversible.</p>
        <form action="reset.php" method="POST" onsubmit="return confirmReset(this);">
            <input type="hidden" name="action" value="reset_all">
            <input type="password" name="password" placeholder="Mot de passe" required>
            <button type="submit" class="reset-btn">Tout supprimer</button>
        </form>
    </div>

    <h2>Enregistrer un paiement ou un crédit</h2>
    <form action="index.php" method="POST">
        <input type="hidden" name="action" value="add_payment">
        
        <label for="client_payment">Client :</label>
        <select name="client" id="client_payment">
            <option value="0">--- Sélectionner un client ---</option>
            <?php
                $clients_result_for_payment->data_seek(0);
                while($client = $clients_result_for_payment->fetch_assoc()): ?>
                <?php
                    $solde_display = ($client['solde_total'] < 0) ? "Solde de " . number_format(abs($client['solde_total']), 2) . " €" : "Déficit de " . number_format($client['solde_total'], 2) . " €";
                ?>
                <option value="<?= $client['id'] ?>"><?= htmlspecialchars($client['nom_client']) ?> (<?= $solde_display ?>)</option>
            <?php endwhile; ?>
        </select>

        <label for="montant_verse_paiement">Montant versé (€) :</label>
        <input type="number" step="0.01" name="montant_verse" id="montant_verse_paiement" required>

        <button type="submit">Enregistrer le paiement</button>
    </form>

    <h2>Historique des ventes</h2>
    <?php if (empty($sales_by_day)): ?>
        <p>Aucune vente enregistrée.</p>
    <?php else: ?>
        <?php
        $client_balances = [];
        $sorted_dates = array_keys($sales_by_day);
        rsort($sorted_dates);
        foreach ($sorted_dates as $date):
            // Format the date for display
            $date_display = date('d F Y', strtotime($date));
        ?>
        <details class="collapsible-table">
            <summary>Ventes du <?= htmlspecialchars($date_display) ?></summary>
            <table style="width:100%;">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Client</th>
                        <th>Type</th>
                        <th>Taille</th>
                        <th>Quantité</th>
                        <th>Prix Total</th>
                        <th>Montant versé</th>
                        <th>Solde Vente</th>
                        <th>Solde Cumulé</th>
                        <th>Heure</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($sales_by_day[$date] as $row):
                    if (!isset($client_balances[$row['client_id']])) {
                        // Fetch the latest balance for each client when first encountered in the loop
                        $stmt = $conn->prepare("SELECT solde_total FROM clients WHERE id = ?");
                        $stmt->bind_param("i", $row['client_id']);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        $client_data = $result->fetch_assoc();
                        $client_balances[$row['client_id']] = $client_data['solde_total'];
                        $stmt->close();
                    }
                    
                    $solde_cumule_display = ($client_balances[$row['client_id']] < 0) ? "Solde de " . number_format(abs($client_balances[$row['client_id']]), 2) . " €" : "Déficit de " . number_format($client_balances[$row['client_id']], 2) . " €";
                    $solde_vente_display = ($row['solde_restant'] < 0) ? "Solde de " . number_format(abs($row['solde_restant']), 2) . " €" : "Déficit de " . number_format($row['solde_restant'], 2) . " €";
                    $time_display = date('H:i', strtotime($row['date_vente']));
                ?>
                <tr>
                    <td data-label="ID"><?= htmlspecialchars($row['id']) ?></td>
                    <td data-label="Client"><?= htmlspecialchars($row['nom_client']) ?></td>
                    <td data-label="Type"><?= htmlspecialchars($row['type_rongeur']) ?></td>
                    <td data-label="Taille"><?= htmlspecialchars($row['taille']) ?></td>
                    <td data-label="Quantité"><?= htmlspecialchars($row['quantite_vendue']) ?></td>
                    <td data-label="Prix Total"><?= number_format($row['montant_total'], 2) ?> €</td>
                    <td data-label="Montant versé"><?= number_format($row['montant_verse'], 2) ?> €</td>
                    <td data-label="Solde Vente" class="<?= $row['solde_restant'] >= 0 ? 'deficit-color' : 'credit-color' ?>">
                        <?= $solde_vente_display ?>
                    </td>
                    <td data-label="Solde Cumulé" class="<?= $client_balances[$row['client_id']] >= 0 ? 'deficit-color' : 'credit-color' ?>">
                        <?= $solde_cumule_display ?>
                    </td>
                    <td data-label="Heure"><?= htmlspecialchars($time_display) ?></td>
                    <td data-label="Action">
                        <form method="POST" onsubmit="return validatePassword(this);">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id_vente" value="<?= htmlspecialchars($row['id']) ?>">
                            <input type="password" name="password" placeholder="Mot de passe" required>
                            <button type="submit" class="delete-btn">Supprimer</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<script>
    const prices = <?= json_encode($prices) ?>;
    const typeRongeurSelect = document.getElementById('type_rongeur');
    const tailleSelect = document.getElementById('taille');
    const clientSelect = document.getElementById('client');
    const nouveauClientInput = document.getElementById('nouveau_client');

    function updateTailleOptions() {
        const selectedType = typeRongeurSelect.value;
        const tailles = prices[selectedType];
        
        tailleSelect.innerHTML = '';
        
        for (const taille in tailles) {
            if (tailles.hasOwnProperty(taille)) {
                const option = document.createElement('option');
                option.value = taille;
                option.textContent = `${taille.charAt(0).toUpperCase() + taille.slice(1)} (${tailles[taille].toFixed(2)} €)`;
                tailleSelect.appendChild(option);
            }
        }
    }

    typeRongeurSelect.addEventListener('change', updateTailleOptions);
    clientSelect.addEventListener('change', function() {
        if (this.value != 0) {
            nouveauClientInput.value = '';
        }
    });
    nouveauClientInput.addEventListener('input', function() {
        if (this.value != '') {
            clientSelect.value = 0;
        }
    });

    updateTailleOptions();

    function validatePassword(form) {
        const passwordInput = form.querySelector('input[name="password"]');
        if (passwordInput.value === '') {
            alert('Veuillez entrer le mot de passe de suppression.');
            return false;
        }
        return confirm('Êtes-vous sûr de vouloir supprimer cette vente ? Cette action est irréversible.');
    }

    // New JavaScript function for reset confirmation
    function confirmReset(form) {
        const passwordInput = form.querySelector('input[name="password"]');
        if (passwordInput.value === '') {
            alert('Veuillez entrer le mot de passe de réinitialisation.');
            return false;
        }
        return confirm('ATTENTION : Êtes-vous certain de vouloir réinitialiser la base de données ? TOUTES les données seront perdues.');
    }

    // --- Chart.js code ---
    const chartData = <?= json_encode($graph_data) ?>;
    const labels = chartData.map(d => d.type_rongeur.charAt(0).toUpperCase() + d.type_rongeur.slice(1));
    const data = chartData.map(d => parseFloat(d.total_revenue));
    const ctx = document.getElementById('salesChart').getContext('2d');

    const salesChart = new Chart(ctx, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [{
                label: 'Revenus totaux (€)',
                data: data,
                backgroundColor: [
                    'rgba(255, 99, 132, 0.8)',
                    'rgba(54, 162, 235, 0.8)',
                    'rgba(255, 206, 86, 0.8)'
                ],
                borderColor: [
                    'rgba(255, 99, 132, 1)',
                    'rgba(54, 162, 235, 1)',
                    'rgba(255, 206, 86, 1)'
                ],
                borderWidth: 1
            }]
        },
        options: {
            scales: {
                y: {
                    beginAtZero: true,
                    title: {
                        display: true,
                        text: 'Revenus en €'
                    }
                }
            },
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    display: false
                }
            }
        }
    });
</script>

</body>
</html>

<?php
$conn->close();
?>
