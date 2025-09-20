<?php
// gestion_stock.php
session_start();

if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    header('Location: login.php');
    exit;
}

include 'config.php';

$message = '';
$error = '';

// Fonctions pour récupérer types et tailles
function getRongeurTypes($conn) {
    $types = [];
    $sql = "SELECT DISTINCT type_rongeur FROM stock ORDER BY type_rongeur";
    $result = $conn->query($sql);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $types[] = $row['type_rongeur'];
        }
    }
    return $types;
}

function getRongeurSizes($conn) {
    $sizes = [];
    $sql = "SELECT DISTINCT taille FROM stock ORDER BY taille";
    $result = $conn->query($sql);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $sizes[] = $row['taille'];
        }
    }
    return $sizes;
}

// --- Récupération du stock et poids ---
$stock_par_type = [];
$quantite_poids = [];
$stock_result = $conn->query("SELECT type_rongeur, taille, quantite, poids FROM stock ORDER BY type_rongeur, taille");
if ($stock_result) {
    while ($row = $stock_result->fetch_assoc()) {
        $type = $row['type_rongeur'];
        $taille = $row['taille'];
        $quantite = $row['quantite'];
        $poids = $row['poids'];

        if (!isset($stock_par_type[$type])) $stock_par_type[$type] = [];
        $stock_par_type[$type][$taille] = $quantite;

        if (!isset($quantite_poids[$type])) $quantite_poids[$type] = [];
        $quantite_poids[$type][$taille] = $poids;
    }
}

// --- Récupération des seuils par taille ---
$seuils_tailles = [];
$result = $conn->query("SELECT type_rongeur, taille, seuil FROM seuils_tailles");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $seuils_tailles[$row['type_rongeur']][$row['taille']] = intval($row['seuil']);
    }
}

// --- Traitement POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Traitement de la suppression d'un mouvement
    if (isset($_POST['action']) && $_POST['action'] === 'delete_mouvement') {
        $id_mouvement = intval($_POST['id']);

        // 1. Récupérer les détails du mouvement à supprimer
        $stmt_select = $conn->prepare("SELECT type_rongeur, taille, quantite, type_action FROM mouvements_stock WHERE id = ?");
        $stmt_select->bind_param("i", $id_mouvement);
        $stmt_select->execute();
        $result_select = $stmt_select->get_result();
        $mouvement = $result_select->fetch_assoc();
        $stmt_select->close();

        if ($mouvement) {
            $type = $mouvement['type_rongeur'];
            $taille = $mouvement['taille'];
            $quantite = $mouvement['quantite'];
            $type_action = $mouvement['type_action'];

            // 2. Annuler l'action du mouvement dans la table 'stock'
            if ($type_action === 'ajout') {
                $stmt_update = $conn->prepare("UPDATE stock SET quantite = quantite - ? WHERE type_rongeur = ? AND taille = ?");
                $stmt_update->bind_param("iss", $quantite, $type, $taille);
            } else { // 'retrait'
                $stmt_update = $conn->prepare("UPDATE stock SET quantite = quantite + ? WHERE type_rongeur = ? AND taille = ?");
                $stmt_update->bind_param("iss", $quantite, $type, $taille);
            }
            $stmt_update->execute();
            $stmt_update->close();

            // 3. Supprimer le mouvement de la table 'mouvements_stock'
            $stmt_delete = $conn->prepare("DELETE FROM mouvements_stock WHERE id = ?");
            $stmt_delete->bind_param("i", $id_mouvement);
            
            if ($stmt_delete->execute()) {
                $message = "Le mouvement d'historique a été annulé avec succès.";
            } else {
                $error = "Erreur lors de la suppression du mouvement.";
            }
            $stmt_delete->close();
        } else {
            $error = "Mouvement non trouvé.";
        }
    }


    // Déterminer le type et la taille finaux à partir des inputs/selects
    $type_final = !empty($_POST['type_rongeur_input']) ? trim($_POST['type_rongeur_input']) : (isset($_POST['type_rongeur_select']) ? trim($_POST['type_rongeur_select']) : '');
    $taille_final = !empty($_POST['taille_input']) ? trim($_POST['taille_input']) : (isset($_POST['taille_select']) ? trim($_POST['taille_select']) : '');
    $quantite = isset($_POST['quantite']) ? intval($_POST['quantite']) : 0;
    
    // Ajout de stock
    if (isset($_POST['action']) && $_POST['action'] === 'add_stock') {
        if ($type_final && $taille_final && $quantite > 0) {
            $stmt = $conn->prepare("INSERT INTO stock (type_rongeur, taille, quantite, poids) VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE quantite = quantite + VALUES(quantite)");
            $stmt->bind_param("ssi", $type_final, $taille_final, $quantite);
            if ($stmt->execute()) {
                // Enregistrer l'ajout dans l'historique
                $stmt_hist = $conn->prepare("INSERT INTO mouvements_stock (type_rongeur, taille, quantite, type_action) VALUES (?, ?, ?, 'ajout')");
                $stmt_hist->bind_param("ssi", $type_final, $taille_final, $quantite);
                $stmt_hist->execute();
                $stmt_hist->close();

                $message = "{$quantite} {$type_final} {$taille_final} ajoutés avec succès.";
            } else {
                $error = "Erreur lors de l'ajout au stock.";
            }
            $stmt->close();
        } else {
            $error = "Veuillez remplir tous les champs correctement.";
        }
    }

    // Retrait de stock
    if (isset($_POST['action']) && $_POST['action'] === 'remove_stock') {
        if ($type_final && $taille_final && $quantite > 0) {
            $stmt_check = $conn->prepare("SELECT quantite FROM stock WHERE type_rongeur = ? AND taille = ?");
            $stmt_check->bind_param("ss", $type_final, $taille_final);
            $stmt_check->execute();
            $result_check = $stmt_check->get_result();
            $row = $result_check->fetch_assoc();
            $current_quantite = $row['quantite'] ?? 0;
            $stmt_check->close();

            if ($current_quantite >= $quantite) {
                $stmt = $conn->prepare("UPDATE stock SET quantite = quantite - ? WHERE type_rongeur = ? AND taille = ?");
                $stmt->bind_param("iss", $quantite, $type_final, $taille_final);
                if ($stmt->execute()) {
                    // Enregistrer le retrait dans l'historique
                    $stmt_hist = $conn->prepare("INSERT INTO mouvements_stock (type_rongeur, taille, quantite, type_action) VALUES (?, ?, ?, 'retrait')");
                    $stmt_hist->bind_param("ssi", $type_final, $taille_final, $quantite);
                    $stmt_hist->execute();
                    $stmt_hist->close();

                    $message = "{$quantite} {$type_final} {$taille_final} retirés du stock.";
                } else {
                    $error = "Erreur lors du retrait du stock.";
                }
                $stmt->close();
            } else {
                $error = "Quantité insuffisante en stock.";
            }
        } else {
            $error = "Veuillez remplir tous les champs correctement.";
        }
    }

    // Réinitialiser le stock
    if (isset($_POST['action']) && $_POST['action'] === 'reset_stock') {
        $type = trim($_POST['type_rongeur']);
        $taille = trim($_POST['taille']);
        $stmt_check = $conn->prepare("SELECT quantite FROM stock WHERE type_rongeur = ? AND taille = ?");
        $stmt_check->bind_param("ss", $type, $taille);
        $stmt_check->execute();
        $result_check = $stmt_check->get_result();
        $row = $result_check->fetch_assoc();
        $quantite = $row['quantite'];
        $stmt_check->close();

        $stmt = $conn->prepare("UPDATE stock SET quantite = 0 WHERE type_rongeur = ? AND taille = ?");
        $stmt->bind_param("ss", $type, $taille);
        if ($stmt->execute()) {
            // Enregistrer la réinitialisation comme un retrait
            $stmt_hist = $conn->prepare("INSERT INTO mouvements_stock (type_rongeur, taille, quantite, type_action) VALUES (?, ?, ?, 'retrait')");
            $stmt_hist->bind_param("ssi", $type, $taille, $quantite);
            $stmt_hist->execute();
            $stmt_hist->close();

            $message = "Stock de {$type} {$taille} réinitialisé.";
        } else {
            $error = "Erreur lors de la réinitialisation du stock.";
        }
        $stmt->close();
    }
    
    // Mettre à jour le seuil par taille
    if (isset($_POST['action']) && $_POST['action'] === 'update_seuil_taille') {
        $type = trim($_POST['type_rongeur']);
        $taille = trim($_POST['taille']);
        $nouveau_seuil = intval($_POST['seuil_critique']);
        if ($type && $taille && $nouveau_seuil > 0) {
            $stmt = $conn->prepare("INSERT INTO seuils_tailles (type_rongeur, taille, seuil) VALUES (?, ?, ?)
                                    ON DUPLICATE KEY UPDATE seuil = VALUES(seuil)");
            $stmt->bind_param("ssi", $type, $taille, $nouveau_seuil);
            if ($stmt->execute()) {
                $message = "Seuil critique pour {$type} {$taille} mis à jour à {$nouveau_seuil}.";
                $seuils_tailles[$type][$taille] = $nouveau_seuil;
            } else {
                $error = "Erreur lors de la mise à jour du seuil.";
            }
            $stmt->close();
        } else {
            $error = "Veuillez entrer un seuil valide.";
        }
    }

    // Mettre à jour le poids
    if (isset($_POST['action']) && $_POST['action'] === 'update_poids') {
        $type = trim($_POST['type_rongeur']);
        $taille = trim($_POST['taille']);
        $poids = floatval($_POST['poids']);
        if ($type && $taille && $poids >= 0) {
            $stmt = $conn->prepare("UPDATE stock SET poids = ? WHERE type_rongeur = ? AND taille = ?");
            $stmt->bind_param("dss", $poids, $type, $taille);
            if ($stmt->execute()) {
                $message = "Poids de {$type} {$taille} mis à jour à {$poids} g.";
                $quantite_poids[$type][$taille] = $poids;
            } else {
                $error = "Erreur lors de la mise à jour du poids.";
            }
            $stmt->close();
        } else {
            $error = "Veuillez saisir un poids valide.";
        }
    }

    // Supprimer un type (et ses seuils/poids/mouvements associés)
    if (isset($_POST['action']) && $_POST['action'] === 'delete_type') {
        $type = trim($_POST['type_rongeur']);
        if ($type) {
            $stmt1 = $conn->prepare("DELETE FROM stock WHERE type_rongeur = ?");
            $stmt1->bind_param("s", $type); $stmt1->execute(); $stmt1->close();

            $stmt2 = $conn->prepare("DELETE FROM seuils_tailles WHERE type_rongeur = ?");
            $stmt2->bind_param("s", $type); $stmt2->execute(); $stmt2->close();

            $stmt3 = $conn->prepare("DELETE FROM mouvements_stock WHERE type_rongeur = ?");
            $stmt3->bind_param("s", $type); $stmt3->execute(); $stmt3->close();

            $message = "Le type '{$type}' et toutes ses données ont été supprimés.";
            unset($seuils_tailles[$type]);
            unset($stock_par_type[$type]);
            unset($quantite_poids[$type]);
        } else {
            $error = "Type invalide.";
        }
    }
}

// --- Alertes pour le stock faible ---
$alertes_stock = [];
foreach ($stock_par_type as $type => $tailles) {
    foreach ($tailles as $taille => $quantite) {
        $seuil = $seuils_tailles[$type][$taille] ?? 30;
        if ($quantite < $seuil) {
            $alertes_stock[] = "⚠️ Attention : stock faible pour {$type} {$taille} ({$quantite} restant, seuil : {$seuil})";
        }
    }
}

// --- Historique mouvements ---
$mouvements_stock = [];
$mouvements_result = $conn->query("SELECT * FROM mouvements_stock ORDER BY date_mouvement DESC LIMIT 50"); // Limite à 50 pour la lisibilité
if ($mouvements_result) {
    while ($row = $mouvements_result->fetch_assoc()) {
        $mouvements_stock[] = $row;
    }
}

// Listes pour formulaires
$types_existants = getRongeurTypes($conn);
$tailles_existantes = getRongeurSizes($conn);

$conn->close();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Gestion du Stock</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">

<?php foreach ($alertes_stock as $alerte): ?>
    <p class="alert alert-warning"><?= htmlspecialchars($alerte) ?></p>
<?php endforeach; ?>

<div class="bouton-droite">
    <a href="index.php" class="button primary-btn">Retour aux ventes</a>
    <a href="logout.php" class="button danger-btn">Se déconnecter</a>
</div>

<h1 class="page-title">Gestion du Stock de Rongeurs</h1>
<?php if ($message) echo "<p class='success-message'>".htmlspecialchars($message)."</p>"; ?>
<?php if ($error) echo "<p class='error-message'>".htmlspecialchars($error)."</p>"; ?>

<h2>Ajouter ou Retirer du Stock</h2>
<form action="gestion_stock.php" method="POST">
    <label>Type de rongeur :</label>
    <select name="type_rongeur_select" id="type_rongeur_select">
        <option value="">--- Sélectionner un type ---</option>
        <?php foreach ($types_existants as $type): ?>
            <option value="<?= htmlspecialchars($type) ?>"><?= ucfirst($type) ?></option>
        <?php endforeach; ?>
        <option value="custom_type">--- Ajouter un rongeur ---</option>
    </select>
    <input type="text" name="type_rongeur_input" id="type_rongeur_input" placeholder="Nouveau type de rongeur" style="display:none;">

    <label>Taille :</label>
    <select name="taille_select" id="taille_select">
        <option value="">--- Sélectionner une taille ---</option>
        <?php foreach ($tailles_existantes as $taille): ?>
            <option value="<?= htmlspecialchars($taille) ?>"><?= ucfirst($taille) ?></option>
        <?php endforeach; ?>
        <option value="custom_taille">--- Ajouter une taille ---</option>
    </select>
    <input type="text" name="taille_input" id="taille_input" placeholder="Nouvelle taille" style="display:none;">

    <label>Quantité :</label>
    <input type="number" name="quantite" min="1" required>
    <button type="submit" name="action" value="add_stock" class="button primary-btn">Ajouter au stock</button>
    <button type="submit" name="action" value="remove_stock" class="button danger-btn">Retirer du stock</button>
</form>

<hr>
<details close>
    <summary><h2>État actuel du stock</h2></summary>
    <?php if (empty($stock_par_type)): ?>
        <p>Le stock est vide.</p>
    <?php else: ?>
        <?php foreach ($stock_par_type as $type => $tailles): ?>
            <details open>
                <summary><h3><?= ucfirst($type) ?></h3></summary>

                <form action="gestion_stock.php" method="POST" onsubmit="return confirm('Supprimer <?= ucfirst($type) ?> et toutes ses données ?');">
                    <input type="hidden" name="type_rongeur" value="<?= htmlspecialchars($type) ?>">
                    <button type="submit" name="action" value="delete_type" class="button danger-btn">Supprimer le type</button>
                </form>

                <table class="collapsible-table">
                    <thead>
                        <tr>
                            <th>Taille</th>
                            <th>Poids (g)</th>
                            <th>Quantité</th>
                            <th>Seuil critique</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tailles as $taille => $quantite): ?>
                            <tr>
                                <td data-label="Taille"><?= ucfirst($taille) ?></td>
                                <td data-label="Poids (g)">
                                    <form action="gestion_stock.php" method="POST" style="display:inline-block;">
                                        <input type="hidden" name="type_rongeur" value="<?= htmlspecialchars($type) ?>">
                                        <input type="hidden" name="taille" value="<?= htmlspecialchars($taille) ?>">
                                        <input type="number" step="0.01" min="0" name="poids" value="<?= $quantite_poids[$type][$taille] ?? 0 ?>" style="width:60px;" required>
                                        <button type="submit" name="action" value="update_poids" class="button primary-btn">OK</button>
                                    </form>
                                </td>
                                <td data-label="Quantité">
                                    <div class="quantite-box quantite-box-medium <?= ($quantite < ($seuils_tailles[$type][$taille] ?? 30)) ? 'quantite-low' : 'quantite-ok' ?>">
                                        <?= htmlspecialchars($quantite) ?>
                                    </div>
                                </td>
                                <td data-label="Seuil critique">
                                    <form action="gestion_stock.php" method="POST" style="display:inline-block;">
                                        <input type="hidden" name="type_rongeur" value="<?= htmlspecialchars($type) ?>">
                                        <input type="hidden" name="taille" value="<?= htmlspecialchars($taille) ?>">
                                        <input type="number" name="seuil_critique" min="1" value="<?= $seuils_tailles[$type][$taille] ?? 30 ?>" style="width:60px;" required>
                                        <button type="submit" name="action" value="update_seuil_taille" class="button primary-btn">OK</button>
                                    </form>
                                </td>
                                <td data-label="Action">
                                    <form action="gestion_stock.php" method="POST" style="display:inline;" onsubmit="return confirm('Réinitialiser <?= ucfirst($type).' '.ucfirst($taille) ?> ?');">
                                        <input type="hidden" name="action" value="reset_stock">
                                        <input type="hidden" name="type_rongeur" value="<?= htmlspecialchars($type) ?>">
                                        <input type="hidden" name="taille" value="<?= htmlspecialchars($taille) ?>">
                                        <button type="submit" class="button danger-btn">Réinitialiser</button>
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

<hr>
<details>
    <summary><h2>Historique des Mouvements</h2></summary>
    <?php if (!empty($mouvements_stock)): ?>
        <table class="history-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Taille</th>
                    <th>Quantité</th>
                    <th>Action</th>
                    <th>Supprimer</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($mouvements_stock as $mouvement): ?>
                    <tr class="<?= ($mouvement['type_action'] === 'ajout') ? 'ajout' : 'retrait' ?>">
                        <td><?= date("d/m/Y H:i", strtotime($mouvement['date_mouvement'])) ?></td>
                        <td><?= htmlspecialchars(ucfirst($mouvement['type_rongeur'])) ?></td>
                        <td><?= htmlspecialchars(ucfirst($mouvement['taille'])) ?></td>
                        <td><?= htmlspecialchars($mouvement['quantite']) ?></td>
                        <td><?= htmlspecialchars(ucfirst($mouvement['type_action'])) ?></td>
                        <td>
                            <form action="gestion_stock.php" method="post" onsubmit="return confirm('Êtes-vous sûr de vouloir supprimer ce mouvement? L\'action sera annulée dans votre stock.');">
                                <input type="hidden" name="action" value="delete_mouvement">
                                <input type="hidden" name="id" value="<?= $mouvement['id'] ?>">
                                <button type="submit" class="button danger-btn">Supprimer</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p>Aucun mouvement de stock enregistré.</p>
    <?php endif; ?>
</details>

<script>
document.getElementById('type_rongeur_select').addEventListener('change', function() {
    const input = document.getElementById('type_rongeur_input');
    if (this.value === 'custom_type') { input.style.display='block'; input.required=true; }
    else { input.style.display='none'; input.required=false; input.value=''; }
});
document.getElementById('taille_select').addEventListener('change', function() {
    const input = document.getElementById('taille_input');
    if (this.value === 'custom_taille') { input.style.display='block'; input.required=true; }
    else { input.style.display='none'; input.required=false; input.value=''; }
});
</script>

</body>
</html>
