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

try {

    // Find player by username
    $stmt = $conn->prepare(
        "SELECT player_id, username, password_hash
         FROM players
         WHERE username = ?"
    );

    // Bind username
    $stmt->bind_param("s", $username);

    // Execute query
    $stmt->execute();

    // Bind result columns
    $stmt->bind_result(
        $playerId,
        $playerUsername,
        $passwordHash
    );

    // Fetch player
    $playerFound = $stmt->fetch();

    // Verify username and password
    if (
        !$playerFound ||
        !password_verify($password, $passwordHash)
    ) {

        http_response_code(401);

        echo json_encode([
            "error" => "Invalid username or password"
        ]);

        $stmt->close();
        $conn->close();
        exit;
    }

    // Login successful
    http_response_code(200);

    echo json_encode([
        "success" => true,
        "message" => "Login successful",
        "player_id" => $playerId,
        "username" => $playerUsername
    ]);

    $stmt->close();

} catch (mysqli_sql_exception $e) {

    http_response_code(500);

    echo json_encode([
        "error" => "Database error"
    ]);
}

$conn->close();