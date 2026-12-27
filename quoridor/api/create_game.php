<?php

header("Content-Type: application/json");

require_once __DIR__ . "/../config/database.php";

// Allow POST requests only
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    header("Allow: POST");

    echo json_encode([
        "error" => "Only POST requests are allowed"
    ]);
    exit;
}

// Read JSON request
$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    http_response_code(400);

    echo json_encode([
        "error" => "Invalid JSON"
    ]);
    exit;
}

// Validate player ID
$playerId = filter_var(
    $data["player_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if ($playerId === false) {
    http_response_code(400);

    echo json_encode([
        "error" => "A valid player_id is required"
    ]);
    exit;
}

try {

    // Verify that the player exists
    $stmt = $conn->prepare(
        "SELECT player_id
         FROM players
         WHERE player_id = ?"
    );

    $stmt->bind_param("i", $playerId);
    $stmt->execute();

    $stmt->store_result();

    if ($stmt->num_rows === 0) {
        http_response_code(404);

        echo json_encode([
            "error" => "Player not found"
        ]);

        $stmt->close();
        exit;
    }

    $stmt->close();

    // Create a waiting game
    $stmt = $conn->prepare(
        "INSERT INTO games
         (player1_id, player2_id, status, winner_id, current_turn)
         VALUES (?, NULL, 'waiting', NULL, ?)"
    );

    $stmt->bind_param(
        "ii",
        $playerId,
        $playerId
    );

    $stmt->execute();

    $gameId = $conn->insert_id;

    $stmt->close();

    http_response_code(201);

    echo json_encode([
        "success" => true,
        "message" => "Game created successfully",
        "game_id" => $gameId,
        "player1_id" => $playerId,
        "status" => "waiting",
        "current_turn" => $playerId
    ]);

} catch (mysqli_sql_exception $e) {

    http_response_code(500);

    echo json_encode([
        "error" => "Database error"
    ]);
}

$conn->close();