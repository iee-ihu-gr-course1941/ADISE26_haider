<?php

$host = "localhost";
$dbname = "quoridor";
$user = "root";
$password = "Thessaloniki110#";

$conn = new mysqli(
    $host,
    $user,
    $password,
    $dbname
);

if($conn->connect_error){
    die("Connection failed");
}

