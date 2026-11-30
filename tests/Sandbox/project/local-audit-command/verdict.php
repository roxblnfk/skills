<?php

// Audit command fixture: fails every skill whose name is given as the first argument,
// passes the rest, and echoes the received prompt length so a test can see stdin arrived.
$failing = $argv[1] ?? '';
$name = getenv('SKILL_AUDIT_NAME') ?: '';
$prompt = stream_get_contents(STDIN);

echo json_encode([
    'status' => $name === $failing ? 'fail' : 'pass',
    'findings' => $name === $failing
        ? [['severity' => 'ERROR', 'code' => 'fixture-fail', 'message' => 'rejected by the fixture auditor', 'file' => 'SKILL.md', 'line' => 1]]
        : [],
    'prompt-bytes' => strlen((string) $prompt),
]);
