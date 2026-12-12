<?php

declare(strict_types=1);

/*
 * Manual HTTP test runner for Availability endpoints.
 * Sends real HTTP requests to a running Laravel server (not via phpunit).
 *
 * Usage:
 *   php tests/Http/run_availability_http_tests.php [baseUrl]
 *
 * Default base URL: http://127.0.0.1:8000
 * Server must be running: php artisan serve
 *
 * Creates two test accounts (A and B), runs ordered CRUD + validation +
 * auth + isolation scenarios, prints a markdown result table, then cleans
 * up rows it created and logs out both tokens.
 */

$baseUrl = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$marker = 'HTTPT-'.substr(uniqid('m', true), -8);

/**
 * @return array{status: int, body: array<string, mixed>, raw: string}
 */
function api(string $method, string $path, ?string $token, ?array $body = null): array
{
    global $baseUrl;

    $headers = ['Accept: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer '.$token;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    $ch = curl_init($baseUrl.$path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body),
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);

        return ['status' => 0, 'body' => ['error' => $err], 'raw' => $err];
    }
    curl_close($ch);
    $decoded = json_decode((string) $raw, true);

    return ['status' => $status, 'body' => is_array($decoded) ? $decoded : [], 'raw' => (string) $raw];
}

/** First 5 chars: MySQL TIME returns HH:MM:SS, request uses HH:MM. */
function hm(mixed $time): ?string
{
    return is_string($time) ? substr($time, 0, 5) : null;
}

/** @var array<int, array{string, string, string, string, string, string}> $rows */
$rows = [];

function check(
    string $endpoint,
    string $scenario,
    int $expected,
    array $res,
    ?Closure $extra = null,
    string $note = ''
): void {
    global $rows;
    $actual = (string) $res['status'];
    $ok = $res['status'] === $expected;
    if ($ok && $extra !== null) {
        $failReason = $extra($res);
        if ($failReason !== null) {
            $ok = false;
            $note = trim($note.' | '.$failReason);
        }
    }
    $rows[] = [
        $endpoint,
        $scenario,
        (string) $expected,
        $actual,
        $ok ? 'PASS' : 'FAIL',
        $note,
    ];
}

function bodyHasId(array $res, int|string $id): bool
{
    $data = $res['body']['data'] ?? null;

    return is_array($data) && in_array($id, array_column($data, 'id'), true);
}

function fieldEquals(array $res, string $field, mixed $expected, ?Closure $transform = null): ?string
{
    $value = $res['body']['data'][$field] ?? '__missing__';
    if ($transform !== null) {
        $value = $transform($value);
    }

    return $value === $expected ? null : "data.{$field}=".var_export($value, true).', expected '.var_export($expected, true);
}

function errorHasKey(array $res, string $key): ?string
{
    return isset($res['body']['errors'][$key]) ? null : "missing validation error for {$key}: ".json_encode($res['body']);
}

function noUnexpectedFields(array $res, array $forbidden): ?string
{
    foreach ($forbidden as $field) {
        if (array_key_exists($field, $res['body']['data'] ?? [])) {
            return "field {$field} leaked into response";
        }
    }

    return null;
}

// ---------------------------------------------------------------------------
// Accounts: register A + B (once), then login. Tokens cached in temp file.
// ---------------------------------------------------------------------------

function ensureToken(string $slot, string $email, string $name): string
{
    $cacheFile = sys_get_temp_dir().'/bebankuliah_http_tokens.json';
    $cache = [];
    if (is_file($cacheFile)) {
        $cache = json_decode((string) file_get_contents($cacheFile), true) ?: [];
    }

    if (! empty($cache[$slot]['token'])) {
        $probe = api('GET', '/api/availability/exceptions', $cache[$slot]['token']);
        if ($probe['status'] === 200) {
            return $cache[$slot]['token'];
        }
    }

    $password = 'Password123!';
    $login = api('POST', '/api/auth/login', null, ['email' => $email, 'password' => $password]);
    if ($login['status'] === 422 && ($login['body']['message'] ?? '') === 'Email atau password salah.') {
        $reg = api('POST', '/api/auth/register', null, [
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
        if ($reg['status'] !== 201) {
            fwrite(STDERR, "Register {$email} failed: HTTP {$reg['status']} {$reg['raw']}\n");
            exit(1);
        }
        $login = api('POST', '/api/auth/login', null, ['email' => $email, 'password' => $password]);
    }
    if ($login['status'] !== 200 || empty($login['body']['token'])) {
        fwrite(STDERR, "Login {$email} failed: HTTP {$login['status']} {$login['raw']}\n");
        fwrite(STDERR, "If HTTP 429: auth rate limit (login 5/min). Wait 60s and rerun.\n");
        exit(1);
    }

    $cache[$slot] = ['token' => $login['body']['token'], 'id' => $login['body']['user']['id']];
    file_put_contents($cacheFile, json_encode($cache));

    return $cache[$slot]['token'];
}

function cachedUserId(string $slot): int
{
    $cacheFile = sys_get_temp_dir().'/bebankuliah_http_tokens.json';
    $cache = json_decode((string) file_get_contents($cacheFile), true) ?: [];

    return (int) ($cache[$slot]['id'] ?? 0);
}

$tokenA = ensureToken('a', 'http_test_a@example.com', 'HTTP Test A');
$tokenB = ensureToken('b', 'http_test_b@example.com', 'HTTP Test B');
$idA = cachedUserId('a');
$idB = cachedUserId('b');

if ($idA === 0 || $idB === 0 || $idA === $idB) {
    fwrite(STDERR, "Account setup failed (ids A={$idA} B={$idB}).\n");
    exit(1);
}

$cleanupIds = ['weekly' => [], 'exceptions' => []];

// ---------------------------------------------------------------------------
// WEEKLY AVAILABILITY
// ---------------------------------------------------------------------------

$w = '/api/availability/weekly';

check('GET /availability/weekly', 'no token', 401, api('GET', $w, null));
check('POST /availability/weekly', 'no token', 401, api('POST', $w, null, [
    'day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00',
]));

$created = api('POST', $w, $tokenA, [
    'day_of_week' => 4,
    'start_time' => '13:00',
    'end_time' => '15:00',
    'user_id' => 99999,
    'foo' => 'bar',
]);
$wkId = (int) ($created['body']['data']['id'] ?? 0);
if ($created['status'] === 201 && $wkId > 0) {
    $cleanupIds['weekly'][] = $wkId;
}
check('POST /availability/weekly', 'valid create + user_id/unknown field injection', 201, $created, function (array $res) use ($idA) {
    $fail = noUnexpectedFields($res, ['foo']);
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'user_id', $idA);
}, 'extra fields must not be mass assigned');

check('POST /availability/weekly', 'equal start/end rejected', 422, api('POST', $w, $tokenA, [
    'day_of_week' => 1, 'start_time' => '19:00', 'end_time' => '19:00',
]), fn (array $r) => errorHasKey($r, 'end_time'));

check('POST /availability/weekly', 'inverted end<start rejected', 422, api('POST', $w, $tokenA, [
    'day_of_week' => 1, 'start_time' => '21:00', 'end_time' => '19:00',
]), fn (array $r) => errorHasKey($r, 'end_time'));

$res = api('POST', $w, $tokenA, [
    'day_of_week' => 1, 'start_time' => '9:00', 'end_time' => '10:00',
]);
if ($res['status'] === 201 && ! empty($res['body']['data']['id'])) {
    $cleanupIds['weekly'][] = (int) $res['body']['data']['id'];
}
check('POST /availability/weekly', 'non-padded time 9:00', 422, $res, fn (array $r) => errorHasKey($r, 'start_time'), 'contract: date_format H:i requires zero padded');

$res = api('POST', $w, $tokenA, [
    'day_of_week' => 1, 'start_time' => '25:00', 'end_time' => '26:00',
]);
if ($res['status'] === 201 && ! empty($res['body']['data']['id'])) {
    $cleanupIds['weekly'][] = (int) $res['body']['data']['id'];
}
check('POST /availability/weekly', 'hour out of range 25:00', 422, $res, fn (array $r) => errorHasKey($r, 'start_time'));

check('POST /availability/weekly', 'missing end_time', 422, api('POST', $w, $tokenA, [
    'day_of_week' => 1, 'start_time' => '19:00',
]), fn (array $r) => errorHasKey($r, 'end_time'));

check('POST /availability/weekly', 'day_of_week 8 out of range', 422, api('POST', $w, $tokenA, [
    'day_of_week' => 8, 'start_time' => '09:00', 'end_time' => '10:00',
]), fn (array $r) => errorHasKey($r, 'day_of_week'));

check('POST /availability/weekly', 'day_of_week 0 out of range', 422, api('POST', $w, $tokenA, [
    'day_of_week' => 0, 'start_time' => '09:00', 'end_time' => '10:00',
]), fn (array $r) => errorHasKey($r, 'day_of_week'));

check('POST /availability/weekly', 'missing start_time', 422, api('POST', $w, $tokenA, [
    'day_of_week' => 1, 'end_time' => '10:00',
]), fn (array $r) => errorHasKey($r, 'start_time'));

$getA = api('GET', $w, $tokenA);
check('GET /availability/weekly', 'owner sees created row', 200, $getA, function (array $res) use ($wkId) {
    return bodyHasId($res, $wkId) ? null : "row id {$wkId} missing from list";
});

$getB = api('GET', $w, $tokenB);
check('GET /availability/weekly', 'other user does not see A row', 200, $getB, function (array $res) use ($wkId) {
    return bodyHasId($res, $wkId) ? "row id {$wkId} leaked to user B" : null;
});

$wkPath = "{$w}/{$wkId}";
$patched = api('PATCH', $wkPath, $tokenA, [
    'day_of_week' => 5,
    'start_time' => '16:00',
    'end_time' => '18:00',
]);
check('PATCH /availability/weekly/{id}', 'owner full update', 200, $patched, function (array $res) {
    $fail = fieldEquals($res, 'day_of_week', 5);
    if ($fail !== null) {
        return $fail;
    }
    $fail = fieldEquals($res, 'start_time', '16:00', fn ($v) => hm($v));
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'end_time', '18:00', fn ($v) => hm($v));
});

$getAfter = api('GET', $w, $tokenA);
check('GET /availability/weekly', 'persistence after update', 200, $getAfter, function (array $res) use ($wkId) {
    if (! bodyHasId($res, $wkId)) {
        return 'row missing';
    }
    foreach (($res['body']['data'] ?? []) as $row) {
        if ($row['id'] == $wkId) {
            if ((int) $row['day_of_week'] !== 5 || hm($row['start_time']) !== '16:00' || hm($row['end_time']) !== '18:00') {
                return 'DB values stale after PATCH: '.json_encode($row);
            }
        }
    }

    return null;
});

check('PATCH /availability/weekly/{id}', 'partial update rejected (full update contract)', 422, api('PATCH', $wkPath, $tokenA, [
    'start_time' => '10:00',
]), fn (array $r) => errorHasKey($r, 'day_of_week'));

check('PATCH /availability/weekly/{id}', 'unknown id', 404, api('PATCH', $w.'/999999', $tokenA, [
    'day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '10:00',
]));

check('PATCH /availability/weekly/{id}', 'cross-account (B edits A)', 404, api('PATCH', $wkPath, $tokenB, [
    'day_of_week' => 6, 'start_time' => '07:00', 'end_time' => '08:00',
]));

$afterCross = api('GET', $w, $tokenA);
check('GET /availability/weekly', 'A row untouched after B PATCH attempt', 200, $afterCross, function (array $res) use ($wkId) {
    foreach (($res['body']['data'] ?? []) as $row) {
        if ($row['id'] == $wkId) {
            return ((int) $row['day_of_week'] === 5 && hm($row['start_time']) === '16:00') ? null : 'row modified by foreign user: '.json_encode($row);
        }
    }

    return 'row missing';
});

check('DELETE /availability/weekly/{id}', 'unknown id', 404, api('DELETE', $w.'/999999', $tokenA));
check('DELETE /availability/weekly/{id}', 'cross-account (B deletes A)', 404, api('DELETE', $wkPath, $tokenB));

$stillThere = api('GET', $w, $tokenA);
check('GET /availability/weekly', 'A row survives B DELETE attempt', 200, $stillThere, function (array $res) use ($wkId) {
    return bodyHasId($res, $wkId) ? null : 'row lost after foreign DELETE';
});

check('DELETE /availability/weekly/{id}', 'owner delete', 200, api('DELETE', $wkPath, $tokenA));
$afterDelete = api('GET', $w, $tokenA);
check('GET /availability/weekly', 'row gone after delete', 200, $afterDelete, function (array $res) use ($wkId) {
    return bodyHasId($res, $wkId) ? 'deleted row still listed' : null;
});

// ---------------------------------------------------------------------------
// AVAILABILITY EXCEPTIONS
// ---------------------------------------------------------------------------

$e = '/api/availability/exceptions';

check('GET /availability/exceptions', 'no token', 401, api('GET', $e, null));
check('POST /availability/exceptions', 'no token', 401, api('POST', $e, null, [
    'date' => '2027-05-10', 'type' => 'unavailable',
]));

$exFull = api('POST', $e, $tokenA, [
    'date' => '2027-05-10',
    'type' => 'unavailable',
    'start_time' => '13:00',
    'end_time' => '15:00',
    'reason' => "{$marker}-original",
    'user_id' => 99999,
    'foo' => 'bar',
]);
$exFullId = (int) ($exFull['body']['data']['id'] ?? 0);
if ($exFull['status'] === 201 && $exFullId > 0) {
    $cleanupIds['exceptions'][] = $exFullId;
}
check('POST /availability/exceptions', 'valid unavailable + injection fields', 201, $exFull, function (array $res) use ($idA) {
    $fail = noUnexpectedFields($res, ['foo']);
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'user_id', $idA);
});

$exExtra = api('POST', $e, $tokenA, [
    'date' => '2027-05-11',
    'type' => 'extra_available',
    'start_time' => '09:00',
    'end_time' => '12:00',
    'reason' => "{$marker}-extra",
]);
$exExtraId = (int) ($exExtra['body']['data']['id'] ?? 0);
if ($exExtra['status'] === 201 && $exExtraId > 0) {
    $cleanupIds['exceptions'][] = $exExtraId;
}
check('POST /availability/exceptions', 'valid extra_available', 201, $exExtra, fn (array $r) => fieldEquals($r, 'type', 'extra_available'));

check('POST /availability/exceptions', 'extra_available missing times', 422, api('POST', $e, $tokenA, [
    'date' => '2027-05-11', 'type' => 'extra_available',
]), function (array $r) {
    return errorHasKey($r, 'start_time') ?? errorHasKey($r, 'end_time');
});

check('POST /availability/exceptions', 'extra_available equal times', 422, api('POST', $e, $tokenA, [
    'date' => '2027-05-11', 'type' => 'extra_available',
    'start_time' => '13:00', 'end_time' => '13:00',
]), fn (array $r) => errorHasKey($r, 'end_time'));

check('POST /availability/exceptions', 'extra_available inverted times', 422, api('POST', $e, $tokenA, [
    'date' => '2027-05-11', 'type' => 'extra_available',
    'start_time' => '15:00', 'end_time' => '13:00',
]), fn (array $r) => errorHasKey($r, 'end_time'));

check('POST /availability/exceptions', 'unavailable equal times (regression)', 422, api('POST', $e, $tokenA, [
    'date' => '2027-05-12', 'type' => 'unavailable',
    'start_time' => '13:00', 'end_time' => '13:00',
]), fn (array $r) => errorHasKey($r, 'end_time'));

check('POST /availability/exceptions', 'unavailable inverted times (regression)', 422, api('POST', $e, $tokenA, [
    'date' => '2027-05-12', 'type' => 'unavailable',
    'start_time' => '15:00', 'end_time' => '13:00',
]), fn (array $r) => errorHasKey($r, 'end_time'));

check('POST /availability/exceptions', 'unsupported type', 422, api('POST', $e, $tokenA, [
    'date' => '2027-05-12', 'type' => 'free',
]), fn (array $r) => errorHasKey($r, 'type'));

check('POST /availability/exceptions', 'wrong date format 10-05-2027', 422, api('POST', $e, $tokenA, [
    'date' => '10-05-2027', 'type' => 'unavailable',
]), fn (array $r) => errorHasKey($r, 'date'));

$res = api('POST', $e, $tokenA, ['date' => '2027-02-30', 'type' => 'unavailable']);
if ($res['status'] === 201 && ! empty($res['body']['data']['id'])) {
    $cleanupIds['exceptions'][] = (int) $res['body']['data']['id'];
}
check('POST /availability/exceptions', 'impossible date 2027-02-30', 422, $res, fn (array $r) => errorHasKey($r, 'date'));

check('POST /availability/exceptions', 'missing date', 422, api('POST', $e, $tokenA, [
    'type' => 'unavailable',
]), fn (array $r) => errorHasKey($r, 'date'));

check('POST /availability/exceptions', 'missing type', 422, api('POST', $e, $tokenA, [
    'date' => '2027-05-12',
]), fn (array $r) => errorHasKey($r, 'type'));

$res = api('POST', $e, $tokenA, [
    'date' => '2027-05-12', 'type' => 'extra_available',
    'start_time' => '25:00', 'end_time' => '26:00',
]);
if ($res['status'] === 201 && ! empty($res['body']['data']['id'])) {
    $cleanupIds['exceptions'][] = (int) $res['body']['data']['id'];
}
check('POST /availability/exceptions', 'hour out of range 25:00', 422, $res, fn (array $r) => errorHasKey($r, 'start_time'));

$res = api('POST', $e, $tokenA, [
    'date' => '2027-05-13', 'type' => 'extra_available',
    'start_time' => '09:00', 'end_time' => '10:00',
    'reason' => str_repeat('x', 300),
]);
if ($res['status'] === 201 && ! empty($res['body']['data']['id'])) {
    $cleanupIds['exceptions'][] = (int) $res['body']['data']['id'];
}
check('POST /availability/exceptions', 'reason over 255 chars', 422, $res, fn (array $r) => errorHasKey($r, 'reason'));

$exGetA = api('GET', $e, $tokenA);
check('GET /availability/exceptions', 'owner sees created rows', 200, $exGetA, function (array $res) use ($exFullId, $exExtraId) {
    if (! bodyHasId($res, $exFullId)) {
        return "row {$exFullId} missing";
    }

    return bodyHasId($res, $exExtraId) ? null : "row {$exExtraId} missing";
});

$exGetB = api('GET', $e, $tokenB);
check('GET /availability/exceptions', 'other user does not see A rows', 200, $exGetB, function (array $res) use ($exFullId, $exExtraId) {
    if (bodyHasId($res, $exFullId)) {
        return "row {$exFullId} leaked to user B";
    }

    return bodyHasId($res, $exExtraId) ? "row {$exExtraId} leaked to user B" : null;
});

$exPath = "{$e}/{$exFullId}";
$update = api('PATCH', $exPath, $tokenA, [
    'date' => '2027-05-20',
    'type' => 'unavailable',
    'start_time' => '16:00',
    'end_time' => '18:00',
    'reason' => "{$marker}-updated",
]);
check('PATCH /availability/exceptions/{id}', 'owner full update returns NEW data', 200, $update, function (array $res) use ($marker) {
    $fail = fieldEquals($res, 'date', '2027-05-20', fn ($v) => substr((string) $v, 0, 10));
    if ($fail !== null) {
        return $fail;
    }
    $fail = fieldEquals($res, 'start_time', '16:00', fn ($v) => hm($v));
    if ($fail !== null) {
        return $fail;
    }
    $fail = fieldEquals($res, 'end_time', '18:00', fn ($v) => hm($v));
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'reason', "{$marker}-updated");
}, 'old-data repro: response must echo payload, not stored values');

$exGetAfter = api('GET', $e, $tokenA);
check('GET /availability/exceptions', 'persistence after update', 200, $exGetAfter, function (array $res) use ($exFullId) {
    foreach (($res['body']['data'] ?? []) as $row) {
        if ($row['id'] == $exFullId) {
            if (substr((string) $row['date'], 0, 10) !== '2027-05-20' || hm($row['start_time']) !== '16:00' || hm($row['end_time']) !== '18:00') {
                return 'DB stale after PATCH: '.json_encode($row);
            }

            return null;
        }
    }

    return 'row missing';
});

check('PATCH /availability/exceptions/{id}', 'partial update rejected (full update contract)', 422, api('PATCH', $exPath, $tokenA, [
    'reason' => 'only partial',
]), function (array $r) {
    return errorHasKey($r, 'date') ?? errorHasKey($r, 'type');
});

check('PATCH /availability/exceptions/{id}', 'unknown id', 404, api('PATCH', $e.'/999999', $tokenA, [
    'date' => '2027-05-20', 'type' => 'unavailable',
]));

check('PATCH /availability/exceptions/{id}', 'cross-account (B edits A)', 404, api('PATCH', $exPath, $tokenB, [
    'date' => '2027-06-01', 'type' => 'unavailable',
    'start_time' => '07:00', 'end_time' => '08:00',
    'reason' => 'cross account overwrite',
]));

$exAfterCross = api('GET', $e, $tokenA);
check('GET /availability/exceptions', 'A row untouched after B PATCH attempt', 200, $exAfterCross, function (array $res) use ($exFullId, $marker) {
    foreach (($res['body']['data'] ?? []) as $row) {
        if ($row['id'] == $exFullId) {
            $ok = substr((string) $row['date'], 0, 10) === '2027-05-20' && hm($row['start_time']) === '16:00' && $row['reason'] === "{$marker}-updated";

            return $ok ? null : 'row modified by foreign user: '.json_encode($row);
        }
    }

    return 'row missing';
});

check('DELETE /availability/exceptions/{id}', 'unknown id', 404, api('DELETE', $e.'/999999', $tokenA));
check('DELETE /availability/exceptions/{id}', 'cross-account (B deletes A)', 404, api('DELETE', $exPath, $tokenB));

$exSurvives = api('GET', $e, $tokenA);
check('GET /availability/exceptions', 'A row survives B DELETE attempt', 200, $exSurvives, function (array $res) use ($exFullId) {
    return bodyHasId($res, $exFullId) ? null : 'row lost after foreign DELETE';
});

check('DELETE /availability/exceptions/{id}', 'owner delete', 200, api('DELETE', $exPath, $tokenA));
$exGone = api('GET', $e, $tokenA);
check('GET /availability/exceptions', 'row gone after delete', 200, $exGone, function (array $res) use ($exFullId) {
    return bodyHasId($res, $exFullId) ? 'deleted row still listed' : null;
});

// ---------------------------------------------------------------------------
// Cleanup rows this run created + logout
// ---------------------------------------------------------------------------

foreach ($cleanupIds['weekly'] as $id) {
    api('DELETE', "{$w}/{$id}", $tokenA);
}
foreach ($cleanupIds['exceptions'] as $id) {
    api('DELETE', "{$e}/{$id}", $tokenA);
}
api('POST', '/api/auth/logout', $tokenA);
api('POST', '/api/auth/logout', $tokenB);
$cacheFile = sys_get_temp_dir().'/bebankuliah_http_tokens.json';
if (is_file($cacheFile)) {
    @unlink($cacheFile);
}

// ---------------------------------------------------------------------------
// Report
// ---------------------------------------------------------------------------

echo "Base URL: {$baseUrl}\n";
echo "Marker: {$marker}\n\n";
echo "| Endpoint | Skenario | Expected | Actual HTTP | Hasil | Catatan |\n";
echo "|---|---|---|---|---|---|\n";
$pass = 0;
$fail = 0;
foreach ($rows as [$endpoint, $scenario, $expected, $actual, $result, $note]) {
    if ($result === 'PASS') {
        $pass++;
    } else {
        $fail++;
    }
    echo "| `{$endpoint}` | {$scenario} | {$expected} | {$actual} | {$result} | {$note} |\n";
}
echo "\nTotal: ".($pass + $fail)." | PASS: {$pass} | FAIL: {$fail}\n";
exit($fail > 0 ? 1 : 0);
