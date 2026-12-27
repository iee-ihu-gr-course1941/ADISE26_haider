<?php

header("Content-Type: application/json");

require_once __DIR__ . "/../config/database.php";

// Allow only GET requests
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    header("Allow: GET");

    echo json_encode([
        "error" => "Only GET requests are allowed"
    ]);
    exit;
}

// Get game ID from URL
$gameId = filter_var(
    $_GET["game_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

// Validate game ID
if ($gameId === false || $gameId === null) {
    http_response_code(400);

    echo json_encode([
        "error" => "Valid game_id is required"
    ]);
    exit;
}

try {

    // Retrieve game information
    $stmt = $conn->prepare(
        "SELECT
            game_id,
            player1_id,
            player2_id,
            status,
            winner_id,
            current_turn
         FROM games
         WHERE game_id = ?"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();

    $stmt->bind_result(
        $id,
        $player1Id,
        $player2Id,
        $status,
        $winnerId,
        $currentTurn
    );

    // Check if game exists
    if (!$stmt->fetch()) {
        $stmt->close();

        http_response_code(404);

        echo json_encode([
            "error" => "Game not found"
        ]);
        exit;
    }

    $stmt->close();

    // Retrieve board state
    $stmt = $conn->prepare(
        "SELECT
            p1_x,
            p1_y,
            p2_x,
            p2_y,
            p1_walls,
            p2_walls
         FROM game_state
         WHERE game_id = ?"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();

    $stmt->bind_result(
        $p1x,
        $p1y,
        $p2x,
        $p2y,
        $p1Walls,
        $p2Walls
    );

    $boardExists = $stmt->fetch();
    $stmt->close();

    // Retrieve placed walls
    $stmt = $conn->prepare(
        "SELECT x, y, orientation
         FROM walls
         WHERE game_id = ?"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();

    $stmt->bind_result(
        $wallX,
        $wallY,
        $orientation
    );

    $walls = [];

    while ($stmt->fetch()) {
        $walls[] = [
            "x" => (int) $wallX,
            "y" => (int) $wallY,
            "orientation" => $orientation
        ];
    }

    $stmt->close();

    // Build JSON response
    $response = [
        "success" => true,
        "game_id" => (int) $id,
        "status" => $status,
        "player1_id" => (int) $player1Id,
        "player2_id" => $player2Id !== null
            ? (int) $player2Id
            : null,
        "current_turn" => (int) $currentTurn,
        "winner_id" => $winnerId !== null
            ? (int) $winnerId
            : null,
        "board" => $boardExists
            ? [
                "player1" => [
                    "x" => (int) $p1x,
                    "y" => (int) $p1y,
                    "walls_remaining" => (int) $p1Walls
                ],
                "player2" => [
                    "x" => (int) $p2x,
                    "y" => (int) $p2y,
                    "walls_remaining" => (int) $p2Walls
                ]
            ]
            : null,
        "walls" => $walls
    ];

    http_response_code(200);

    echo json_encode($response);

} catch (mysqli_sql_exception $e) {

    http_response_code(500);

    echo json_encode([
        "error" => "Database error"
    ]);
}

$conn->close();