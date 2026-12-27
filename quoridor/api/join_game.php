<?php

header("Content-Type: application/json");

require_once __DIR__ . "/../config/database.php";

// Allow only POST requests
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    header("Allow: POST");

    echo json_encode([
        "error" => "Only POST requests are allowed"
    ]);
    exit;
}

// Read JSON input
$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    http_response_code(400);

    echo json_encode([
        "error" => "Invalid JSON"
    ]);
    exit;
}

// Validate game and player IDs
$gameId = filter_var(
    $data["game_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

$playerId = filter_var(
    $data["player_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if ($gameId === false || $playerId === false) {
    http_response_code(400);

    echo json_encode([
        "error" => "Valid game_id and player_id are required"
    ]);
    exit;
}

try {

    // Start transaction
    $conn->begin_transaction();

    // Lock game row to prevent simultaneous joins
    $stmt = $conn->prepare(
        "SELECT player1_id, player2_id, status
         FROM games
         WHERE game_id = ?
         FOR UPDATE"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();

    $stmt->bind_result(
        $player1Id,
        $player2Id,
        $status
    );

    if (!$stmt->fetch()) {
        $stmt->close();
        $conn->rollback();

        http_response_code(404);
        echo json_encode(["error" => "Game not found"]);
        exit;
    }

    $stmt->close();

    // Check game availability
    if ($status !== "waiting" || $player2Id !== null) {
        $conn->rollback();

        http_response_code(409);
        echo json_encode(["error" => "Game is not available"]);
        exit;
    }

    // Prevent joining own game
    if ($player1Id == $playerId) {
        $conn->rollback();

        http_response_code(400);
        echo json_encode([
            "error" => "Cannot join your own game"
        ]);
        exit;
    }

    // Check player exists
    $stmt = $conn->prepare(
        "SELECT player_id FROM players WHERE player_id = ?"
    );

    $stmt->bind_param("i", $playerId);
    $stmt->execute();
    $stmt->store_result();

    if ($stmt->num_rows === 0) {
        $stmt->close();
        $conn->rollback();

        http_response_code(404);
        echo json_encode(["error" => "Player not found"]);
        exit;
    }

    $stmt->close();

    // Assign Player 2 and activate game
    $stmt = $conn->prepare(
        "UPDATE games
         SET player2_id = ?, status = 'active'
         WHERE game_id = ?"
    );

    $stmt->bind_param("ii", $playerId, $gameId);
    $stmt->execute();
    $stmt->close();

    // Initialize board state
    $stmt = $conn->prepare(
        "INSERT INTO game_state
         (game_id, p1_x, p1_y, p2_x, p2_y, p1_walls, p2_walls)
         VALUES (?, 4, 0, 4, 8, 10, 10)"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();
    $stmt->close();

    // Commit transaction
    $conn->commit();

    http_response_code(200);

    echo json_encode([
        "success" => true,
        "message" => "Game joined successfully",
        "game_id" => $gameId,
        "player1_id" => $player1Id,
        "player2_id" => $playerId,
        "status" => "active",
        "current_turn" => $player1Id,
        "board" => [
            "player1" => ["x" => 4, "y" => 0, "walls" => 10],
            "player2" => ["x" => 4, "y" => 8, "walls" => 10]
        ]
    ]);

} catch (mysqli_sql_exception $e) {

    $conn->rollback();

    http_response_code(500);

    echo json_encode([
        "error" => "Database error"
    ]);
}

$conn->close();