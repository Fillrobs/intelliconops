<?php

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $_SERVER['REQUEST_URI'] === '/api/tags') {
    header('Content-Type: application/json');
    header('X-Phase3-Test-Fixture: ollama-timeout');
    echo json_encode([
        'models' => [[
            'name' => 'nomic-embed-text:v1.5',
            'digest' => '0a109f422b47e3a30ba2b10eca18548e944e8a23073ee3f3e947efcf3c45e59f',
        ]],
    ], JSON_THROW_ON_ERROR);

    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_SERVER['REQUEST_URI'] === '/api/embed') {
    sleep(8);
    http_response_code(503);

    return;
}

http_response_code(404);
