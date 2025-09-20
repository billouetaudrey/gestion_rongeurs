<?php
// reset.php
include 'config.php';

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reset_all') {
    if (isset($_POST['password']) && $_POST['password'] === DELETE_PASSWORD) {
        $conn->begin_transaction();
        try {
            // L'ordre est important !
            // 1. Désactiver la vérification des clés étrangères temporairement
            $conn->query("SET FOREIGN_KEY_CHECKS = 0;");

            // 2. Vider d'abord la table 'ventes' (qui est la table enfant)
            $conn->query("TRUNCATE TABLE ventes");
            
            // 3. Puis vider la table 'clients' (qui est la table parent)
            $conn->query("TRUNCATE TABLE clients");
            
            // 4. Réactiver la vérification des clés étrangères
            $conn->query("SET FOREIGN_KEY_CHECKS = 1;");

            $conn->commit();
            $message = "La base de données a été réinitialisée avec succès !";
            header("Location: index.php?message=" . urlencode($message));
            exit();
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            $error = "Erreur lors de la réinitialisation de la base de données : " . $e->getMessage();
            header("Location: index.php?error=" . urlencode($error));
            exit();
        }
    } else {
        $error = "Mot de passe incorrect. Réinitialisation refusée.";
        header("Location: index.php?error=" . urlencode($error));
        exit();
    }
}
?>
