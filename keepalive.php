<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => true]);