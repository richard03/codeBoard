<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../src/repo.php';
echo json_encode(['ok' => true, 'git' => repo_git_available(), 'zip' => class_exists('ZipArchive'), 'php' => PHP_VERSION]);
