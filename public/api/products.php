<?php
declare(strict_types=1);

// ITCS333 A5 - Products CRUD API (PDO + prepared statements)
require_once __DIR__ . '/../../src/db.php';

header('Content-Type: application/json; charset=utf-8');

function respond(int $code, $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function get_connection(): PDO
{
    return db();
}

function normalize(array $r): array
{
    return [
        'id'    => (int) $r['id'],
        'name'  => $r['name'],
        'price' => (float) $r['price'],
        'stock' => (int) $r['stock'],
    ];
}

function find_product(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
    $st->execute([':id' => $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ? normalize($row) : null;
}

/** Returns the id from ?id=, or null if missing/not a positive integer. */
function read_id(): ?int
{
    if (!isset($_GET['id']) || !is_string($_GET['id'])) {
        return null;
    }
    $raw = trim($_GET['id']);
    if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 18) {
        return null;
    }
    return (int) $raw;
}

function read_json_body(): ?array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/** Validate and return [cleanData, errors]. $requireAll = name & price required. */
function validate(array $in): array
{
    $errors = [];
    $clean = [];

    // name
    if (!array_key_exists('name', $in) || !is_string($in['name'])) {
        $errors['name'] = 'required, 1-100 characters';
    } else {
        $name = trim($in['name']);
        $len = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
        if ($len < 1 || $len > 100) {
            $errors['name'] = 'required, 1-100 characters';
        } else {
            $clean['name'] = $name;
        }
    }

    // price
    if (!array_key_exists('price', $in) || is_bool($in['price']) || !is_numeric($in['price'])
        || (is_string($in['price']) && trim($in['price']) === '')) {
        $errors['price'] = 'required, number >= 0';
    } else {
        $price = (float) $in['price'];
        if (!is_finite($price) || $price < 0) {
            $errors['price'] = 'required, number >= 0';
        } else {
            $clean['price'] = $price;
        }
    }

    // stock (optional, default 0)
    if (!array_key_exists('stock', $in) || $in['stock'] === null) {
        $clean['stock'] = 0;
    } else {
        $s = $in['stock'];
        $ok = false;
        if (is_int($s)) {
            $ok = $s >= 0;
        } elseif (is_float($s)) {
            $ok = $s >= 0 && floor($s) === $s && $s < 9.0e15;
            $s = $ok ? (int) $s : $s;
        } elseif (is_string($s) && preg_match('/^\d{1,15}$/', trim($s))) {
            $s = (int) trim($s);
            $ok = true;
        }
        if ($ok) {
            $clean['stock'] = (int) $s;
        } else {
            $errors['stock'] = 'optional, integer >= 0';
        }
    }

    return [$clean, $errors];
}

try {
    $pdo = get_connection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    switch ($method) {
        case 'GET':
            if (isset($_GET['id'])) {
                $id = read_id();
                $product = $id === null ? null : find_product($pdo, $id);
                if ($product === null) {
                    respond(404, ['error' => 'not found']);
                }
                respond(200, $product);
            }
            $rows = $pdo->query('SELECT id, name, price, stock FROM products ORDER BY id')
                        ->fetchAll(PDO::FETCH_ASSOC);
            respond(200, array_map('normalize', $rows));

        case 'POST':
            $body = read_json_body();
            if ($body === null) {
                respond(422, ['error' => 'validation', 'fields' => ['body' => 'valid JSON object required']]);
            }
            [$clean, $errors] = validate($body);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $st = $pdo->prepare('INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)');
            $st->execute([':name' => $clean['name'], ':price' => $clean['price'], ':stock' => $clean['stock']]);
            $newId = (int) $pdo->lastInsertId();
            $product = find_product($pdo, $newId) ?? ['id' => $newId] + $clean;
            respond(201, $product);

        case 'PUT':
            $id = read_id();
            $existing = $id === null ? null : find_product($pdo, $id);
            if ($existing === null) {
                respond(404, ['error' => 'not found']);
            }
            $body = read_json_body();
            if ($body === null) {
                respond(422, ['error' => 'validation', 'fields' => ['body' => 'valid JSON object required']]);
            }
            // Merge: fields not sent keep their current value
            $merged = array_merge(
                ['name' => $existing['name'], 'price' => $existing['price'], 'stock' => $existing['stock']],
                array_intersect_key($body, ['name' => 1, 'price' => 1, 'stock' => 1])
            );
            [$clean, $errors] = validate($merged);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $st = $pdo->prepare('UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id');
            $st->execute([
                ':name' => $clean['name'], ':price' => $clean['price'],
                ':stock' => $clean['stock'], ':id' => $id,
            ]);
            respond(200, find_product($pdo, $id));

        case 'DELETE':
            $id = read_id();
            if ($id === null || find_product($pdo, $id) === null) {
                respond(404, ['error' => 'not found']);
            }
            $st = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $st->execute([':id' => $id]);
            respond(200, ['deleted' => true]);

        default:
            header('Allow: GET, POST, PUT, DELETE');
            respond(405, ['error' => 'method not allowed']);
    }
} catch (Throwable $e) {
    respond(500, ['error' => 'server error']);
}
