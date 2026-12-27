<?php

header("Content-Type: application/json");

require_once __DIR__ . "/../config/database.php";

// Allow only POST requests
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);

    echo json_encode([
        "error" => "Only POST requests are allowed"
    ]);
    exit;
}

// Read JSON request
$data = json_decode(file_get_contents("php://input"), true);

// Validate JSON
if (!is_array($data)) {
    http_response_code(400);

    echo json_encode([
        "error" => "Invalid JSON"
    ]);
    exit;
}

// Get username and password
$username = $data["username"] ?? "";
$password = $data["password"] ?? "";

// Validate input
if (
    !is_string($username) ||
    !is_string($password) ||
    trim($username) === "" ||
    $password === ""
) {
    http_response_code(400);

    echo json_encode([
        "error" => "Username and password are required"
    ]);
    exit;
}

$username = trim($username);

// Check username length
if (strlen($username) > 50) {
    http_response_code(400);

    echo json_encode([
        "error" => "Username must not exceed 50 bytes"
    ]);
    exit;
}

try {

    // Hash password
    $passwordHash = password_hash(
        $password,
        PASSWORD_DEFAULT
    );

    // Prepare SQL query
    $stmt = $conn->prepare(
        "INSERT INTO players (username, password_hash)
         VALUES (?, ?)"
    );

    // Bind parameters
    $stmt->bind_param(
        "ss",
        $username,
        $passwordHash
    );

    // Execute query
    $stmt->execute();

    // Get newly created player ID
    $playerId = $conn->insert_id;

    http_response_code(201);

    echo json_encode([
        "success" => true,
        "message" => "Player registered successfully",
        "player_id" => $playerId
    ]);

    $stmt->close();

} catch (mysqli_sql_exception $e) {

    // Duplicate username
    if ($e->getCode() == 1062) {

        http_response_code(409);

        echo json_encode([
            "error" => "Username already exists"
        ]);

    } else {

        http_response_code(500);

        echo json_encode([
            "error" => "Database error"
        ]);
    }
}

$conn->close();