<?php

header("Content-Type: application/json");

require_once __DIR__ . "/../config/database.php";

// Send JSON response
function respond(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

// Validate integer
function validInt($value, int $min, int $max): ?int {
    if (!is_int($value) && !is_string($value)) {
        return null;
    }

    $result = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        [
            "options" => [
                "min_range" => $min,
                "max_range" => $max
            ]
        ]
    );

    return $result === false ? null : $result;
}

// Check board boundaries
function inside(int $x, int $y): bool {
    return $x >= 0 && $x <= 8 && $y >= 0 && $y <= 8;
}

// Check whether a wall blocks movement
function edgeBlocked(
    int $x1,
    int $y1,
    int $x2,
    int $y2,
    array $walls
): bool {

    foreach ($walls as $wall) {

        $wx = (int) $wall["x"];
        $wy = (int) $wall["y"];
        $orientation = strtoupper($wall["orientation"]);

        // Horizontal wall blocks vertical movement
        if ($orientation === "H" && $x1 === $x2) {

            $lowY = min($y1, $y2);

            if (
                $lowY === $wy &&
                ($x1 === $wx || $x1 === $wx + 1)
            ) {
                return true;
            }
        }

        // Vertical wall blocks horizontal movement
        if ($orientation === "V" && $y1 === $y2) {

            $lowX = min($x1, $x2);

            if (
                $lowX === $wx &&
                ($y1 === $wy || $y1 === $wy + 1)
            ) {
                return true;
            }
        }
    }

    return false;
}

// Check whether wall placement overlaps or crosses another wall
function wallConflicts(array $newWall, array $walls): bool {

    foreach ($walls as $wall) {

        $x = (int) $wall["x"];
        $y = (int) $wall["y"];
        $orientation = strtoupper($wall["orientation"]);

        $nx = $newWall["x"];
        $ny = $newWall["y"];
        $no = $newWall["orientation"];

        // Same orientation: overlapping segments
        if ($orientation === $no) {

            if ($no === "H" && $y === $ny &&
                abs($x - $nx) <= 1) {
                return true;
            }

            if ($no === "V" && $x === $nx &&
                abs($y - $ny) <= 1) {
                return true;
            }
        }

        // Perpendicular walls cannot cross at the same intersection
        if ($orientation !== $no &&
            $x === $nx && $y === $ny) {
            return true;
        }
    }

    return false;
}

// Breadth-first search to verify a path to the goal
function pathExists(
    int $startX,
    int $startY,
    int $goalY,
    array $walls
): bool {

    $queue = [[$startX, $startY]];
    $head = 0;

    $visited = [];
    $visited["$startX,$startY"] = true;

    $directions = [
        [1, 0],
        [-1, 0],
        [0, 1],
        [0, -1]
    ];

    while ($head < count($queue)) {

        [$x, $y] = $queue[$head++];

        if ($y === $goalY) {
            return true;
        }

        foreach ($directions as [$dx, $dy]) {

            $nx = $x + $dx;
            $ny = $y + $dy;

            if (!inside($nx, $ny)) {
                continue;
            }

            if (edgeBlocked($x, $y, $nx, $ny, $walls)) {
                continue;
            }

            $key = "$nx,$ny";

            if (isset($visited[$key])) {
                continue;
            }

            $visited[$key] = true;
            $queue[] = [$nx, $ny];
        }
    }

    return false;
}

// Allow POST only
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Allow: POST");
    respond(405, ["error" => "Only POST requests are allowed"]);
}

// Read JSON
$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    respond(400, ["error" => "Invalid JSON"]);
}

// Validate request
$gameId = validInt($data["game_id"] ?? null, 1, PHP_INT_MAX);
$playerId = validInt($data["player_id"] ?? null, 1, PHP_INT_MAX);
$x = validInt($data["x"] ?? null, 0, 7);
$y = validInt($data["y"] ?? null, 0, 7);

$orientation = $data["orientation"] ?? null;

if (
    $gameId === null ||
    $playerId === null ||
    $x === null ||
    $y === null ||
    !is_string($orientation) ||
    !in_array($orientation, ["H", "V"], true)
) {
    respond(400, [
        "error" => "Invalid game_id, player_id, x, y or orientation"
    ]);
}

try {

    $conn->begin_transaction();

    // Lock game row
    $stmt = $conn->prepare(
        "SELECT player1_id, player2_id, status, current_turn
         FROM games
         WHERE game_id = ?
         FOR UPDATE"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();

    $game = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$game) {
        $conn->rollback();
        respond(404, ["error" => "Game not found"]);
    }

    if ($game["status"] !== "active") {
        $conn->rollback();
        respond(409, ["error" => "Game is not active"]);
    }

    $p1 = (int) $game["player1_id"];
    $p2 = (int) $game["player2_id"];

    if ($playerId !== $p1 && $playerId !== $p2) {
        $conn->rollback();
        respond(403, ["error" => "Player is not in this game"]);
    }

    if ($playerId !== (int) $game["current_turn"]) {
        $conn->rollback();
        respond(409, ["error" => "Not your turn"]);
    }

    // Get game state
    $stmt = $conn->prepare(
        "SELECT p1_x, p1_y, p2_x, p2_y, p1_walls, p2_walls
         FROM game_state
         WHERE game_id = ?
         FOR UPDATE"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();

    $state = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$state) {
        $conn->rollback();
        respond(500, ["error" => "Game state not found"]);
    }

    $isPlayer1 = ($playerId === $p1);

    $remainingWalls = (int) (
        $isPlayer1 ? $state["p1_walls"] : $state["p2_walls"]
    );

    if ($remainingWalls <= 0) {
        $conn->rollback();
        respond(409, ["error" => "No walls remaining"]);
    }

    // Retrieve existing walls
    $stmt = $conn->prepare(
        "SELECT x, y, orientation
         FROM walls
         WHERE game_id = ?"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();

    $walls = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $newWall = [
        "x" => $x,
        "y" => $y,
        "orientation" => $orientation
    ];

    // Check overlap and crossing
    if (wallConflicts($newWall, $walls)) {
        $conn->rollback();

        respond(400, [
            "error" => "Wall overlaps or crosses another wall"
        ]);
    }

    // Add proposed wall for path validation
    $testWalls = $walls;
    $testWalls[] = $newWall;

    // Both players must retain a path to their goal
    $p1Path = pathExists(
        (int) $state["p1_x"],
        (int) $state["p1_y"],
        8,
        $testWalls
    );

    $p2Path = pathExists(
        (int) $state["p2_x"],
        (int) $state["p2_y"],
        0,
        $testWalls
    );

    if (!$p1Path || !$p2Path) {
        $conn->rollback();

        respond(400, [
            "error" => "Wall would block all paths to a goal"
        ]);
    }

    // Insert wall
    $stmt = $conn->prepare(
        "INSERT INTO walls (game_id, x, y, orientation)
         VALUES (?, ?, ?, ?)"
    );

    $stmt->bind_param(
        "iiis",
        $gameId,
        $x,
        $y,
        $orientation
    );

    $stmt->execute();
    $stmt->close();

    // Deduct wall from current player
    $wallColumn = $isPlayer1 ? "p1_walls" : "p2_walls";

    $stmt = $conn->prepare(
        "UPDATE game_state
         SET $wallColumn = $wallColumn - 1
         WHERE game_id = ?"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();
    $stmt->close();

    // Switch turns
    $nextTurn = $isPlayer1 ? $p2 : $p1;

    $stmt = $conn->prepare(
        "UPDATE games
         SET current_turn = ?
         WHERE game_id = ?"
    );

    $stmt->bind_param("ii", $nextTurn, $gameId);
    $stmt->execute();
    $stmt->close();

    // Commit all changes
    $conn->commit();

    respond(200, [
        "success" => true,
        "message" => "Wall placed successfully",
        "game_id" => $gameId,
        "player_id" => $playerId,
        "wall" => $newWall,
        "walls_remaining" => $remainingWalls - 1,
        "current_turn" => $nextTurn
    ]);

} catch (mysqli_sql_exception $e) {

    $conn->rollback();

    respond(500, ["error" => "Database error"]);
}