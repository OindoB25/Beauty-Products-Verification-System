<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require_once __DIR__ . '/config/db.php';

$code = trim($_GET['code'] ?? '');

if (empty($code)) {
    echo json_encode(['success' => false, 'message' => 'No code provided.']);
    exit();
}

$conn = getDBConnection();

// Only return products that are NOT soft-deleted
$stmt = $conn->prepare(
    "SELECT name, batch_number, mfg_date, exp_date, description, ingredients 
     FROM products 
     WHERE unique_code = ? AND deleted_at IS NULL"
);
$stmt->bind_param('s', $code);
$stmt->execute();
$result = $stmt->get_result();

if ($row = $result->fetch_assoc()) {
    $today   = date('Y-m-d');
    $expired = ($row['exp_date'] < $today);

    echo json_encode([
        'found'        => true,
        'expired'      => $expired,
        'name'         => $row['name'],
        'batch_number' => $row['batch_number'],
        'mfg_date'     => $row['mfg_date'],
        'exp_date'     => $row['exp_date'],
        'description'  => $row['description'],
        'ingredients'  => $row['ingredients']
    ]);
} else {
    echo json_encode(['found' => false]);
}

$stmt->close();
$conn->close();
?>