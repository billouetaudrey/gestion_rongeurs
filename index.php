<?php
// index.php
session_start();

// Si l'utilisateur n'est pas déjà connecté via la session
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    // Vérifier si un cookie d'authentification est présent
    if (isset($_COOKIE['auth_token'])) {
        // En production, vous devriez valider ce token dans votre base de données pour plus de sécurité.
        // Par exemple: $user = getUserByToken($_COOKIE['auth_token']);
        
        // Pour cet exemple, nous supposons que la simple présence du cookie est suffisante.
        // Si le token est valide, recréer la session de l'utilisateur.
        $_SESSION['loggedin'] = true;
        // Vous pouvez également stocker l'username ici si votre token le permet.
        // $_SESSION['username'] = $user['username'];
        
    } else {
        // Pas de session ni de cookie d'authentification, rediriger vers la page de connexion
        header('Location: login.php');
        exit;
    }
}

include 'config.php';

$message = $_GET['message'] ?? '';
$error = $_GET['error'] ?? '';

// --- GESTION DE L'ENREGISTREMENT D'UN PAIEMENT ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_payment') {
    $client_id = intval($_POST['client']);
    $montant_verse = floatval($_POST['montant_verse']);

    if ($client_id == 0) {
        $error = "Veuillez sélectionner un client.";
    } else {
        $conn->begin_transaction();
        try {
            // Mise à jour du solde client
            $stmt = $conn->prepare("UPDATE clients SET solde_total = solde_total - ? WHERE id = ?");
            $stmt->bind_param("di", $montant_verse, $client_id);
            $stmt->execute();
            $stmt->close();

            // Enregistrement dans la table des paiements
            $date_heure_paiement = date('Y-m-d H:i:s');
            $type_paiement = ($montant_verse < 0) ? 'crédit' : 'paiement';
            $stmt_paiement = $conn->prepare("INSERT INTO paiements (client_id, montant, type_paiement, date_paiement) VALUES (?, ?, ?, ?)");
            $stmt_paiement->bind_param("idss", $client_id, $montant_verse, $type_paiement, $date_heure_paiement);
            $stmt_paiement->execute();
            $stmt_paiement->close();

            $conn->commit();

            if ($montant_verse < 0) {
                $message = "Crédit de " . number_format(abs($montant_verse), 2) . " € annulé avec succès pour le client.";
            } else {
                $message = "Paiement de " . number_format($montant_verse, 2) . " € enregistré avec succès pour le client.";
            }
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            $error = "Erreur lors de l'enregistrement du paiement : " . $e->getMessage();
        }
    }
    header("Location: index.php?message=" . urlencode($message) . "&error=" . urlencode($error));
    exit;
}

// --- GESTION DE L'ENREGISTREMENT DE LA VENTE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_sale') {
    $client_id = intval($_POST['client']);
    $nouveau_client = trim($_POST['nouveau_client']);
    $type_rongeur = $conn->real_escape_string($_POST['type_rongeur']);
    $taille = $conn->real_escape_string($_POST['taille']);
    $quantite_vendue = intval($_POST['quantite_vendue']);
    $montant_verse = floatval($_POST['montant_verse']);
    
    // Récupération de la date du formulaire
    $date_vente = $_POST['date_vente'];
    $date_heure_vente = $date_vente . ' ' . date('H:i:s');

    // Récupérer les prix depuis la BDD
    $stmt_prices = $conn->prepare("SELECT prix FROM prices WHERE type_rongeur = ? AND taille = ?");
    $stmt_prices->bind_param("ss", $type_rongeur, $taille);
    $stmt_prices->execute();
    $prices_result = $stmt_prices->get_result();
    $price_row = $prices_result->fetch_assoc();
    $prix_unitaire = $price_row['prix'] ?? null;
    $stmt_prices->close();

    if ($prix_unitaire === null) {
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
            $montant_total_vente = $prix_unitaire * $quantite_vendue;
            $solde_vente = $montant_total_vente - $montant_verse;

            $conn->begin_transaction();
            try {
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
                $stmt->execute();
                $stmt->close();

                $sql_vente = "INSERT INTO ventes (client_id, type_rongeur, taille, quantite_vendue, prix_unitaire, montant_total, montant_verse, solde_restant, date_vente) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt_vente = $conn->prepare($sql_vente);
                $stmt_vente->bind_param("issiddiss", $client_id, $type_rongeur, $taille, $quantite_vendue, $prix_unitaire, $montant_total_vente, $montant_verse, $solde_vente, $date_heure_vente);
                $stmt_vente->execute();
                $stmt_vente->close();
                
                $conn->commit();

                $solde_vente_display = ($solde_vente < 0) ? "Crédit de " . number_format(abs($solde_vente), 2) . " €" : "Déficit de " . number_format($solde_vente, 2) . " €";
                $nouveau_solde_display = ($nouveau_solde_total < 0) ? "Solde total de " . number_format(abs($nouveau_solde_total), 2) . " €" : "Déficit total de " . number_format($nouveau_solde_total, 2) . " €";
                
                $message = "Vente enregistrée avec succès ! " . $solde_vente_display . ". Nouveau solde total pour le client : " . $nouveau_solde_display;
            } catch (mysqli_sql_exception $e) {
                $conn->rollback();
                $error = "Erreur lors de l'enregistrement de la vente : " . $e->getMessage();
            }
        }
    }
    header("Location: index.php?message=" . urlencode($message) . "&error=" . urlencode($error));
    exit;
}

// --- GESTION DE L'ENREGISTREMENT D'UNE DÉPENSE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_depense') {
    $montant_depense = floatval($_POST['montant_depense']);
    $description_depense = $conn->real_escape_string($_POST['description_depense']);
    $date_depense = $_POST['date_depense'];
    $date_heure_depense = $date_depense . ' ' . date('H:i:s');

    $sql_depense = "INSERT INTO depenses (montant, description, date_depense) VALUES (?, ?, ?)";
    $stmt_depense = $conn->prepare($sql_depense);
    $stmt_depense->bind_param("dss", $montant_depense, $description_depense, $date_heure_depense);
    
    if ($stmt_depense->execute()) {
        $message = "Dépense de " . number_format($montant_depense, 2) . " € enregistrée avec succès.";
    } else {
        $error = "Erreur lors de l'enregistrement de la dépense : " . $stmt_depense->error;
    }
    $stmt_depense->close();
    header("Location: index.php?message=" . urlencode($message) . "&error=" . urlencode($error));
    exit;
}

// --- GESTION DE LA SUPPRESSION D'UNE VENTE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_sale') {
    $id_vente = intval($_POST['id_vente']);
    
    $conn->begin_transaction();
    try {
        $stmt_fetch = $conn->prepare("SELECT client_id, solde_restant FROM ventes WHERE id = ?");
        $stmt_fetch->bind_param("i", $id_vente);
        $stmt_fetch->execute();
        $result = $stmt_fetch->get_result();
        $sale_to_delete = $result->fetch_assoc();
        $stmt_fetch->close();
        
        if ($sale_to_delete) {
            $client_id_to_update = $sale_to_delete['client_id'];
            $solde_a_retirer = $sale_to_delete['solde_restant'];
            
            $stmt_update_solde = $conn->prepare("UPDATE clients SET solde_total = solde_total - ? WHERE id = ?");
            $stmt_update_solde->bind_param("di", $solde_a_retirer, $client_id_to_update);
            $stmt_update_solde->execute();
            $stmt_update_solde->close();
            
            $sql = "DELETE FROM ventes WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id_vente);
            $stmt->execute();
            $stmt->close();
            
            $conn->commit();
            $message = "Vente #{$id_vente} supprimée avec succès et solde client mis à jour.";
        } else {
            $error = "Erreur: Vente non trouvée.";
            $conn->rollback();
        }
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        $error = "Erreur lors de la suppression de la vente : " . $e->getMessage();
    }
    header("Location: index.php?message=" . urlencode($message) . "&error=" . urlencode($error));
    exit;
}

// --- GESTION DE LA SUPPRESSION D'UNE DÉPENSE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_depense') {
    $id_depense = intval($_POST['id_depense']);
    
    $sql = "DELETE FROM depenses WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $id_depense);
    
    if ($stmt->execute()) {
        $message = "Dépense #{$id_depense} supprimée avec succès.";
    } else {
        $error = "Erreur lors de la suppression de la dépense : " . $stmt->error;
    }
    $stmt->close();
    header("Location: index.php?message=" . urlencode($message) . "&error=" . urlencode($error));
    exit;
}

// --- GESTION DE LA SUPPRESSION D'UN PAIEMENT/CRÉDIT ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_payment') {
    $id_paiement = intval($_POST['id_paiement']);
    
    // Récupérer le montant du paiement pour mettre à jour le solde du client
    $stmt_fetch = $conn->prepare("SELECT client_id, montant FROM paiements WHERE id = ?");
    $stmt_fetch->bind_param("i", $id_paiement);
    $stmt_fetch->execute();
    $result = $stmt_fetch->get_result();
    $payment_to_delete = $result->fetch_assoc();
    $stmt_fetch->close();

    if ($payment_to_delete) {
        $conn->begin_transaction();
        try {
            // Mettre à jour le solde du client en annulant l'effet du paiement
            $client_id_to_update = $payment_to_delete['client_id'];
            $montant_a_ajouter = $payment_to_delete['montant'];
            
            // Si c'était un paiement, on rajoute le montant au solde du client.
            // Si c'était un crédit, on soustrait le montant.
            $stmt_update_solde = $conn->prepare("UPDATE clients SET solde_total = solde_total + ? WHERE id = ?");
            $stmt_update_solde->bind_param("di", $montant_a_ajouter, $client_id_to_update);
            $stmt_update_solde->execute();
            $stmt_update_solde->close();
            
            // Supprimer l'enregistrement du paiement
            $sql = "DELETE FROM paiements WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id_paiement);
            $stmt->execute();
            $stmt->close();
            
            $conn->commit();
            $message = "Paiement/crédit #{$id_paiement} supprimé avec succès et solde client mis à jour.";
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            $error = "Erreur lors de la suppression du paiement/crédit : " . $e->getMessage();
        }
    } else {
        $error = "Erreur: Paiement/crédit non trouvé.";
    }
    header("Location: index.php?message=" . urlencode($message) . "&error=" . urlencode($error));
    exit;
}

// --- CALCUL DU SOLDE GLOBAL ACTUEL ---
$stmt_global = $conn->prepare("SELECT SUM(solde_total) AS total_balance FROM clients");
$stmt_global->execute();
$result_global = $stmt_global->get_result();
$global_balance_data = $result_global->fetch_assoc();
$global_balance = $global_balance_data['total_balance'] ?? 0;
$stmt_global->close();

if ($global_balance > 0) {
    $global_balance_display = "Déficit total: " . number_format($global_balance, 2) . " €";
    $global_balance_class = "deficit-color";
} else {
    $global_balance_display = "Solde total: " . number_format(abs($global_balance), 2) . " €";
    $global_balance_class = "credit-color";
}

// --- CALCUL DES TOTAUX ---
$today = date('Y-m-d');

$stmt_daily_sales = $conn->prepare("SELECT SUM(montant_total) AS total_daily FROM ventes WHERE DATE(date_vente) = ?");
$stmt_daily_sales->bind_param("s", $today);
$stmt_daily_sales->execute();
$daily_sales_data = $stmt_daily_sales->get_result()->fetch_assoc();
$daily_total_sales = $daily_sales_data['total_daily'] ?? 0;
$stmt_daily_sales->close();

$stmt_monthly_sales = $conn->prepare("SELECT SUM(montant_total) AS total_monthly FROM ventes WHERE YEAR(date_vente) = YEAR(CURRENT_DATE()) AND MONTH(date_vente) = MONTH(CURRENT_DATE())");
$stmt_monthly_sales->execute();
$monthly_sales_data = $stmt_monthly_sales->get_result()->fetch_assoc();
$monthly_total_sales = $monthly_sales_data['total_monthly'] ?? 0;
$stmt_monthly_sales->close();

$stmt_monthly_expenses = $conn->prepare("SELECT SUM(montant) AS total_monthly_expenses FROM depenses WHERE YEAR(date_depense) = YEAR(CURRENT_DATE()) AND MONTH(date_depense) = MONTH(CURRENT_DATE())");
$stmt_monthly_expenses->execute();
$monthly_expenses_data = $stmt_monthly_expenses->get_result()->fetch_assoc();
$monthly_total_expenses = $monthly_expenses_data['total_monthly_expenses'] ?? 0;
$stmt_monthly_expenses->close();
$net_monthly_sales = $monthly_total_sales - $monthly_total_expenses;

$stmt_yearly_sales = $conn->prepare("SELECT SUM(montant_total) AS total_yearly FROM ventes WHERE YEAR(date_vente) = YEAR(CURRENT_DATE())");
$stmt_yearly_sales->execute();
$yearly_sales_data = $stmt_yearly_sales->get_result()->fetch_assoc();
$yearly_total_sales = $yearly_sales_data['total_yearly'] ?? 0;
$stmt_yearly_sales->close();

$stmt_yearly_expenses = $conn->prepare("SELECT SUM(montant) AS total_yearly_expenses FROM depenses WHERE YEAR(date_depense) = YEAR(CURRENT_DATE())");
$stmt_yearly_expenses->execute();
$yearly_expenses_data = $stmt_yearly_expenses->get_result()->fetch_assoc();
$yearly_total_expenses = $yearly_expenses_data['total_yearly_expenses'] ?? 0;
$stmt_yearly_expenses->close();
$net_yearly_sales = $yearly_total_sales - $yearly_total_expenses;

// Récupération des prix depuis la base de données
$prices = [];
$prices_result_db = $conn->query("SELECT * FROM prices ORDER BY type_rongeur, taille");
if ($prices_result_db->num_rows > 0) {
    while ($row = $prices_result_db->fetch_assoc()) {
        $prices[$row['type_rongeur']][$row['taille']] = floatval($row['prix']);
    }
}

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

// Récupération de l'historique des dépenses
$depenses_result = $conn->query("SELECT * FROM depenses ORDER BY date_depense DESC");

// Récupération de l'historique des paiements
$paiements_result = $conn->query("SELECT p.*, c.nom_client FROM paiements p JOIN clients c ON p.client_id = c.id ORDER BY date_paiement DESC");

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
        .collapsible-section {
            background-color: #eaf7e2;
            border-radius: 8px;
            padding: 15px;
            text-align: center;
            margin-top: 20px;
            margin-bottom: 20px;
        }
    </style>
</head>
<body>

<div class="bouton-droite">
    <a href="gestion_stock.php" class="button primary-btn">Gérer le stock</a>
    <a href="logout.php" class="button danger-btn">Se déconnecter</a>
</div>

<div class="container">
    <h1 class="page-title">Gestion des ventes de rongeurs</h1>
    
<details class="collapsible-section">
    <summary>
        <h2>Nos Prix</h2>
    </summary>
    <?php foreach ($prices as $type_rongeur => $tailles): ?>
        <div class="price-group">
            <h3><?= ucfirst($type_rongeur) ?></h3>
            <?php foreach ($tailles as $taille => $prix): ?>
                <div class="price-item">
                    <span><?= ucfirst($taille) ?></span>
                    <span><?= number_format($prix, 2) ?> €</span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
    <a href="gestion_prix.php" class="button primary-btn full-width-btn">Gérer les prix</a>
</details>

    <details class="collapsible-section">
        <summary>
            <h2>Résumé des ventes</h2>
        </summary>
        <h3>Ventes du jour : <strong><?= number_format($daily_total_sales, 2) ?> €</strong></h3>
        <h3>Ventes nettes du mois : <strong><?= number_format($net_monthly_sales, 2) ?> €</strong></h3>
        <h3>Ventes nettes de l'année : <strong><?= number_format($net_yearly_sales, 2) ?> €</strong></h3>
    </details>
    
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
            <option value="">--- Sélectionner un type ---</option>
            <?php foreach ($prices as $type_rongeur => $tailles): ?>
                <option value="<?= htmlspecialchars($type_rongeur) ?>"><?= ucfirst($type_rongeur) ?></option>
            <?php endforeach; ?>
        </select>
        
        <label for="taille">Taille :</label>
        <select name="taille" id="taille" required>
            <option value="">--- Sélectionner une taille ---</option>
        </select>
        
        <label for="quantite_vendue">Quantité vendue :</label>
        <input type="number" name="quantite_vendue" id="quantite_vendue" min="1" required>
        
        <label for="montant_verse">Somme versée par l'acheteur (€) :</label>
        <input type="number" step="0.01" name="montant_verse" id="montant_verse" required>

        <button type="submit" class="button primary-btn">Enregistrer la vente</button>
    </form>
    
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

        <button type="submit" class="button primary-btn">Enregistrer le paiement</button>
    </form>

    <h2>Enregistrer une dépense</h2>
    <form action="index.php" method="POST">
        <input type="hidden" name="action" value="add_depense">
        
        <label for="description_depense">Description de la dépense :</label>
        <input type="text" name="description_depense" id="description_depense" required>
        
        <label for="montant_depense">Montant de la dépense (€) :</label>
        <input type="number" step="0.01" name="montant_depense" id="montant_depense" required>
        
        <label for="date_depense">Date de la dépense :</label>
        <input type="date" name="date_depense" id="date_depense" value="<?= date('Y-m-d') ?>" required>

        <button type="submit" class="button primary-btn">Enregistrer la dépense</button>
    </form>


    <details class="collapsible-table">
        <summary>
            <h2>Historique des paiements</h2>
        </summary>
        <?php if ($paiements_result->num_rows > 0): ?>
            <table style="width: 100%;">
...
<thead>
    <tr>
        <th>Client</th>
        <th>Montant</th>
        <th>Type</th>
        <th>Date</th>
        <th>Action</th> </tr>
</thead>
<tbody>
    <?php while ($row = $paiements_result->fetch_assoc()): ?>
        <tr>
            <td data-label="Client"><?= htmlspecialchars($row['nom_client']) ?></td>
            <td data-label="Montant" class="<?= $row['montant'] < 0 ? 'credit-color' : '' ?>"><?= number_format($row['montant'], 2) ?> €</td>
            <td data-label="Type"><?= htmlspecialchars(ucfirst($row['type_paiement'])) ?></td>
            <td data-label="Date"><?= date('d/m/Y H:i', strtotime($row['date_paiement'])) ?></td>
            <td data-label="Action">
                <form method="POST" onsubmit="return confirm('Êtes-vous sûr de vouloir supprimer ce paiement/crédit ? Cette action est irréversible.');">
                    <input type="hidden" name="action" value="delete_payment">
                    <input type="hidden" name="id_paiement" value="<?= htmlspecialchars($row['id']) ?>">
                    <button type="submit" class="button danger-btn">Supprimer</button>
                </form>
            </td>
        </tr>
    <?php endwhile; ?>
</tbody>
            </table>
        <?php else: ?>
            <p>Aucun paiement ou crédit enregistré.</p>
        <?php endif; ?>
    </details>


    <details class="collapsible-table">
        <summary>
            <h2>Historique des ventes</h2>
        </summary>
        <?php if (empty($sales_by_day)): ?>
            <p>Aucune vente enregistrée.</p>
        <?php else: ?>
            <?php
            // Fetch all client balances once to avoid multiple DB calls inside the loop
            $client_balances_query = $conn->query("SELECT id, solde_total FROM clients");
            $client_balances = [];
            while ($row = $client_balances_query->fetch_assoc()) {
                $client_balances[$row['id']] = $row['solde_total'];
            }
            $sorted_dates = array_keys($sales_by_day);
            rsort($sorted_dates);
            foreach ($sorted_dates as $date):
                $date_display = date('d F Y', strtotime($date));
            ?>
            <details class="collapsible-table" open>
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
                            <form method="POST" onsubmit="return confirm('Êtes-vous sûr de vouloir supprimer cette vente ? Cette action est irréversible.');">
                                <input type="hidden" name="action" value="delete_sale">
                                <input type="hidden" name="id_vente" value="<?= htmlspecialchars($row['id']) ?>">
                                <button type="submit" class="button danger-btn">Supprimer</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
            <?php endforeach; ?>
        <?php endif; ?>
    </details>

    <details class="collapsible-table">
        <summary>
            <h2>Historique des dépenses</h2>
        </summary>
        <?php if ($depenses_result->num_rows > 0): ?>
            <table style="width: 100%;">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Montant</th>
                        <th>Description</th>
                        <th>Date</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($row = $depenses_result->fetch_assoc()): ?>
                        <tr>
                            <td data-label="ID"><?= htmlspecialchars($row['id']) ?></td>
                            <td data-label="Montant"><?= number_format($row['montant'], 2) ?> €</td>
                            <td data-label="Description"><?= htmlspecialchars($row['description']) ?></td>
                            <td data-label="Date"><?= date('d/m/Y H:i', strtotime($row['date_depense'])) ?></td>
                            <td data-label="Action">
                                <form method="POST" onsubmit="return confirm('Êtes-vous sûr de vouloir supprimer cette dépense ? Cette action est irréversible.');">
                                    <input type="hidden" name="action" value="delete_depense">
                                    <input type="hidden" name="id_depense" value="<?= htmlspecialchars($row['id']) ?>">
                                    <button type="submit" class="button danger-btn">Supprimer</button>
                                </form>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p>Aucune dépense enregistrée.</p>
        <?php endif; ?>
    </details>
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
        
        tailleSelect.innerHTML = '<option value="">--- Sélectionner une taille ---</option>';
        
        if (tailles) {
            for (const taille in tailles) {
                if (tailles.hasOwnProperty(taille)) {
                    const option = document.createElement('option');
                    option.value = taille;
                    option.textContent = `${taille.charAt(0).toUpperCase() + taille.slice(1)} (${tailles[taille].toFixed(2)} €)`;
                    tailleSelect.appendChild(option);
                }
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

    // Initial call to populate the size dropdown
    updateTailleOptions();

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
