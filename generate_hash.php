<?php
$password = '';
$hashed_password = password_hash($password, PASSWORD_DEFAULT);

echo "Votre mot de passe haché est : <br>";
echo htmlspecialchars($hashed_password);
?>
