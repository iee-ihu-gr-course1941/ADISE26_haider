<?php

header("Content-Type: application/json");

require_once __DIR__ . "/../config/database.php";

function respond(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Allow: POST");
    respond(405, ["error" => "Only POST requests are allowed"]);
}

$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    respond(400, ["error" => "Invalid JSON"]);
}

function validInt($value, int $min, int $max): ?int {
    if (!is_int($value) && !is_string($value)) {
        return null;
    }

    $result = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ["options" => ["min_range" => $min, "max_range" => $max]]
    );

    return $result === false ? null : $result;
}

$gameId = validInt($data["game_id"] ?? null, 1, PHP_INT_MAX);
$playerId = validInt($data["player_id"] ?? null, 1, PHP_INT_MAX);
$x = validInt($data["x"] ?? null, 0, 8);
$y = validInt($data["y"] ?? null, 0, 8);

if ($gameId === null || $playerId === null ||
    $x === null || $y === null) {
    respond(400, ["error" => "Invalid game_id, player_id, x or y"]);
}

function inside(int $x, int $y): bool {
    return $x >= 0 && $x <= 8 && $y >= 0 && $y <= 8;
}

function edgeBlocked(
    int $x1, int $y1,
    int $x2, int $y2,
    array $walls
): bool {

    foreach ($walls as $wall) {
        $wx = $wall["x"];
        $wy = $wall["y"];
        $o = strtoupper($wall["orientation"]);

        // Horizontal wall blocks vertical movement
        if ($o === "H" && $x1 === $x2) {
            $lowY = min($y1, $y2);

            if ($lowY === $wy &&
                ($x1 === $wx || $x1 === $wx + 1)) {
                return true;
            }
        }

        // Vertical wall blocks horizontal movement
        if ($o === "V" && $y1 === $y2) {
            $lowX = min($x1, $x2);

            if ($lowX === $wx &&
                ($y1 === $wy || $y1 === $wy + 1)) {
                return true;
            }
        }
    }

    return false;
}

function legalMoves(
    int $px, int $py,
    int $ox, int $oy,
    array $walls
): array {

    $moves = [];
    $directions = [
        [1, 0], [-1, 0],
        [0, 1], [0, -1]
    ];

    foreach ($directions as [$dx, $dy]) {

        $nx = $px + $dx;
        $ny = $py + $dy;

        if (!inside($nx, $ny)) {
            continue;
        }

        if (edgeBlocked($px, $py, $nx, $ny, $walls)) {
            continue;
        }

        // Normal move
        if ($nx !== $ox || $ny !== $oy) {
            $moves[] = [$nx, $ny];
            continue;
        }

        // Opponent is adjacent: try jumping
        $jx = $ox + $dx;
        $jy = $oy + $dy;

        if (inside($jx, $jy) &&
            !edgeBlocked($ox, $oy, $jx, $jy, $walls)) {

            $moves[] = [$jx, $jy];
            continue;
        }

        // Straight jump blocked: allow diagonal alternatives
        $sideDirections = $dx !== 0
            ? [[0, 1], [0, -1]]
            : [[1, 0], [-1, 0]];

        foreach ($sideDirections as [$sx, $sy]) {
            $diagX = $ox + $sx;
            $diagY = $oy + $sy;

            if (inside($diagX, $diagY) &&
                !edgeBlocked($ox, $oy, $diagX, $diagY, $walls)) {

                $moves[] = [$diagX, $diagY];
            }
        }
    }

    return $moves;
}

try {

    $conn->begin_transaction();

    // Lock game record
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

    // Get board state
    $stmt = $conn->prepare(
        "SELECT p1_x, p1_y, p2_x, p2_y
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

    if ($playerId === $p1) {
        $px = (int) $state["p1_x"];
        $py = (int) $state["p1_y"];
        $ox = (int) $state["p2_x"];
        $oy = (int) $state["p2_y"];
        $positionColumn = "p1";
        $nextTurn = $p2;
        $goalY = 8;
    } else {
        $px = (int) $state["p2_x"];
        $py = (int) $state["p2_y"];
        $ox = (int) $state["p1_x"];
        $oy = (int) $state["p1_y"];
        $positionColumn = "p2";
        $nextTurn = $p1;
        $goalY = 0;
    }

    // Retrieve walls
    $stmt = $conn->prepare(
        "SELECT x, y, orientation
         FROM walls
         WHERE game_id = ?"
    );

    $stmt->bind_param("i", $gameId);
    $stmt->execute();

    $walls = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Calculate legal moves
    $moves = legalMoves($px, $py, $ox, $oy, $walls);

    $isLegal = false;

    foreach ($moves as $move) {
        if ($move[0] === $x && $move[1] === $y) {
            $isLegal = true;
            break;
        }
    }

    if (!$isLegal) {
        $conn->rollback();

        respond(400, [
            "error" => "Illegal move",
            "legal_moves" => array_map(
                fn($m) => ["x" => $m[0], "y" => $m[1]],
                $moves
            )
        ]);
    }

    // Update pawn position
    $sql = "UPDATE game_state
            SET {$positionColumn}_x = ?,
                {$positionColumn}_y = ?
            WHERE game_id = ?";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iii", $x, $y, $gameId);
    $stmt->execute();
    $stmt->close();

    // Check win condition
    $won = ($y === $goalY);

    if ($won) {

        $stmt = $conn->prepare(
            "UPDATE games
             SET status = 'finished',
                 winner_id = ?
             WHERE game_id = ?"
        );

        $stmt->bind_param("ii", $playerId, $gameId);

    } else {

        $stmt = $conn->prepare(
            "UPDATE games
             SET current_turn = ?
             WHERE game_id = ?"
        );

        $stmt->bind_param("ii", $nextTurn, $gameId);
    }

    $stmt->execute();
    $stmt->close();

    $conn->commit();

    respond(200, [
        "success" => true,
        "message" => $won ? "Player won the game" : "Move successful",
        "game_id" => $gameId,
        "player_id" => $playerId,
        "position" => ["x" => $x, "y" => $y],
        "status" => $won ? "finished" : "active",
        "winner_id" => $won ? $playerId : null,
        "current_turn" => $won ? null : $nextTurn
    ]);

} catch (mysqli_sql_exception $e) {

    $conn->rollback();

    respond(500, ["error" => "Database error"]);
}