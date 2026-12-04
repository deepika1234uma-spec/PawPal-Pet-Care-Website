<?php
// Generate hashed password for testing
$password = '123456'; // your plain password
$hash = password_hash($password, PASSWORD_DEFAULT);
echo $hash;
?>
