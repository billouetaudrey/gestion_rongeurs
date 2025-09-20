<?php
// gestion_prix.php
session_start();
include 'config.php';

// Vérification de la session d'authentification principale.
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    // Si l'utilisateur n'est pas connecté du tout, on le redirige vers la page de connexion principale.
    header('Location: login.php');
    exit;
}

$message = '';
$error = '';

// GESTION DE LA DÉCONNEXION
if (isset($_GET['logout']) && $_GET['logout'] == 'true') {
    // La déconnexion doit détruire toute la session.
    session_destroy();
    header('Location: index.php?message=' . urlencode('Vous avez été déconnecté.'));
    exit;
}

// GESTION DE LA MISE À JOUR DES PRIX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_price') {
    $id = intval($_POST['id']);
    $prix = floatval($_POST['prix']);
    $type_rongeur = $conn->real_escape_string($_POST['type_rongeur']);
    $taille = $conn->real_escape_string($_POST['taille']);

    // Vérification de la présence des champs
    if ($id <= 0 || $prix < 0) {
        $error = "Données invalides pour la mise à jour.";
    } else {
        $stmt = $conn->prepare("UPDATE prices SET prix = ? WHERE id = ?");
        $stmt->bind_param("di", $prix, $id);
        if ($stmt->execute()) {
            $message = "Prix mis à jour avec succès.";
        } else {
            $error = "Erreur lors de la mise à jour : " . $stmt->error;
        }
        $stmt->close();
    }
}

// GESTION DE L'AJOUT D'UN NOUVEAU PRIX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_price') {
    $type_rongeur = $conn->real_escape_string($_POST['new_type_rongeur']);
    $taille = $conn->real_escape_string($_POST['new_taille']);
    $prix = floatval($_POST['new_prix']);

    if (empty($type_rongeur) || empty($taille) || $prix <= 0) {
        $error = "Veuillez remplir tous les champs correctement.";
    } else {
        $stmt = $conn->prepare("INSERT INTO prices (type_rongeur, taille, prix) VALUES (?, ?, ?)");
        $stmt->bind_param("ssd", $type_rongeur, $taille, $prix);
        if ($stmt->execute()) {
            $message = "Nouveau prix ajouté avec succès.";
        } else {
            $error = "Erreur lors de l'ajout du prix : " . $stmt->error;
        }
        $stmt->close();
    }
}

// GESTION DE LA SUPPRESSION D'UN PRIX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_price') {
    $id = intval($_POST['id']);
    if ($id > 0) {
        $stmt = $conn->prepare("DELETE FROM prices WHERE id = ?");
        $stmt->bind_param("i", $id);
        if ($stmt->execute()) {
            $message = "Prix supprimé avec succès.";
        } else {
            $error = "Erreur lors de la suppression : " . $stmt->error;
        }
        $stmt->close();
    }
}

// Récupération et regroupement des prix pour l'affichage
$prices_result = $conn->query("SELECT * FROM prices ORDER BY type_rongeur, taille");
$prices_by_type = [];
if ($prices_result->num_rows > 0) {
    while ($row = $prices_result->fetch_assoc()) {
        $prices_by_type[$row['type_rongeur']][] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Prix</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <h1 class="page-title">Gestion des Prix des Rongeurs</h1>
    
    <div class="button-container top-buttons">
        <a href="index.php" class="button primary-btn">Retour à l'accueil</a>
        <a href="gestion_prix.php?logout=true" class="button danger-btn">Se déconnecter</a>
    </div>

    <?php if (!empty($message)): ?>
        <p class="success-message"><?= htmlspecialchars($message) ?></p>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <p class="error-message"><?= htmlspecialchars($error) ?></p>
    <?php endif; ?>

    <h2>Modifier les prix existants</h2>
    <div class="price-list">
        <?php if (!empty($prices_by_type)): ?>
            <?php foreach ($prices_by_type as $type_rongeur => $prices): ?>
                <div class="price-group">
                    <h3><?= ucfirst($type_rongeur) ?></h3>
                    <?php foreach ($prices as $row): ?>
                        <div class="price-item">
                            <form action="gestion_prix.php" method="POST" class="price-form">
                                <input type="hidden" name="action" value="update_price">
                                <input type="hidden" name="id" value="<?= $row['id'] ?>">
                                <input type="hidden" name="type_rongeur" value="<?= htmlspecialchars($row['type_rongeur']) ?>">
                                <input type="hidden" name="taille" value="<?= htmlspecialchars($row['taille']) ?>">

                                <label for="prix_<?= $row['id'] ?>"><?= ucfirst($row['taille']) ?> :</label>
                                <input type="number" name="prix" id="prix_<?= $row['id'] ?>" value="<?= number_format($row['prix'], 2, '.', '') ?>" step="0.01" required>
                                <button type="submit" class="price-btn update-price-btn">MàJ</button>
                            </form>
                            <form action="gestion_prix.php" method="POST" onsubmit="return confirm('Êtes-vous sûr de vouloir supprimer ce prix ?');" class="price-form">
                                <input type="hidden" name="action" value="delete_price">
                                <input type="hidden" name="id" value="<?= $row['id'] ?>">
                                <button type="submit" class="price-btn delete-price-btn">Suppr.</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p>Aucun prix trouvé dans la base de données.</p>
        <?php endif; ?>
    </div>

    <div class="add-price-form">
        <h2>Ajouter un nouveau prix</h2>
        <form action="gestion_prix.php" method="POST">
            <input type="hidden" name="action" value="add_price">
            <label for="new_type_rongeur">Type de rongeur :</label>
            <input type="text" name="new_type_rongeur" id="new_type_rongeur" required>
            <label for="new_taille">Taille :</label>
            <input type="text" name="new_taille" id="new_taille" required>
            <label for="new_prix">Prix (€) :</label>
            <input type="number" name="new_prix" id="new_prix" step="0.01" required>
            <button type="submit" class="add-btn">Ajouter</button>
        </form>
    </div>
</div>
</body>
</html>
<?php
$conn->close();
?>
