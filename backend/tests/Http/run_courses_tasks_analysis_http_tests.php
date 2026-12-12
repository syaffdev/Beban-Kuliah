<?php

declare(strict_types=1);

/*
 * Manual HTTP test runner for Courses, Tasks, and Analysis endpoints.
 * Sends real HTTP requests to a running Laravel server (not via phpunit).
 *
 * Usage:
 *   php tests/Http/run_courses_tasks_analysis_http_tests.php [baseUrl]
 *
 * Default base URL: http://127.0.0.1:8000
 * Server must be running: php artisan serve
 *
 * Uses accounts http_test_a@example.com / http_test_b@example.com (login only,
 * register is rate limited). Tracks every row it creates, computes expected
 * analysis output independently, then cleans up its own rows.
 * App timezone is UTC; PHP CLI timezone is UTC (verified at audit time).
 */

$baseUrl = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$marker = 'HTC-'.substr(uniqid('m', true), -8);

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

function fieldEquals(array $res, string $field, mixed $expected): ?string
{
    $data = $res['body']['data'] ?? [];
    if (! is_array($data) || ! array_key_exists($field, $data)) {
        return "data.{$field} missing, expected ".var_export($expected, true);
    }
    $value = $data[$field];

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

function ensureToken(string $slot, string $email): string
{
    $cacheFile = sys_get_temp_dir().'/bebankuliah_http_tokens.json';
    $cache = [];
    if (is_file($cacheFile)) {
        $cache = json_decode((string) file_get_contents($cacheFile), true) ?: [];
    }

    if (! empty($cache[$slot]['token'])) {
        $probe = api('GET', '/api/courses', $cache[$slot]['token']);
        if ($probe['status'] === 200) {
            return $cache[$slot]['token'];
        }
    }

    $password = 'Password123!';
    $login = api('POST', '/api/auth/login', null, ['email' => $email, 'password' => $password]);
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

$tokenA = ensureToken('a', 'http_test_a@example.com');
$tokenB = ensureToken('b', 'http_test_b@example.com');
$idA = cachedUserId('a');
$idB = cachedUserId('b');

if ($idA === 0 || $idB === 0 || $idA === $idB) {
    fwrite(STDERR, "Account setup failed (ids A={$idA} B={$idB}).\n");
    exit(1);
}

/** @var array<int|string, array<string, mixed>> $aCourses rows owned by A still alive */
$aCourses = [];
/** @var array<int|string, array<string, mixed>> $aTasks rows owned by A still alive */
$aTasks = [];
/** @var array<int|string, array<string, mixed>> $bCourses */
$bCourses = [];
/** @var array<int|string, array<string, mixed>> $bTasks */
$bTasks = [];

// ===========================================================================
// COURSES
// ===========================================================================

$c = '/api/courses';

check('GET /courses', 'no token', 401, api('GET', $c, null));
check('POST /courses', 'no token', 401, api('POST', $c, null, [
    'name' => 'X', 'code' => 'X1', 'credits' => 3,
]));

$code1 = $marker.'-C1';
$courseA1 = api('POST', $c, $tokenA, [
    'name' => 'Course Audit Satu',
    'code' => $code1,
    'credits' => 4,
    'user_id' => 99999,
    'foo' => 'bar',
]);
$cA1 = (int) ($courseA1['body']['data']['id'] ?? 0);
if ($courseA1['status'] === 201 && $cA1 > 0) {
    $aCourses[$cA1] = ['code' => $code1];
}
check('POST /courses', 'valid create + user_id/unknown injection', 201, $courseA1, function (array $res) use ($idA) {
    $fail = noUnexpectedFields($res, ['foo']);
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'user_id', $idA);
}, 'code unique per user');

check('POST /courses', 'duplicate code same user', 422, api('POST', $c, $tokenA, [
    'name' => 'Dup', 'code' => $code1, 'credits' => 3,
]), fn (array $r) => errorHasKey($r, 'code'));

$courseB1 = api('POST', $c, $tokenB, [
    'name' => 'Course B Satu',
    'code' => $code1,
    'credits' => 2,
]);
$cB1 = (int) ($courseB1['body']['data']['id'] ?? 0);
if ($courseB1['status'] === 201 && $cB1 > 0) {
    $bCourses[$cB1] = ['code' => $code1];
}
check('POST /courses', 'same code allowed for different user', 201, $courseB1);

check('POST /courses', 'credits 0 below min', 422, api('POST', $c, $tokenA, [
    'name' => 'Bad', 'code' => $marker.'-Z0', 'credits' => 0,
]), fn (array $r) => errorHasKey($r, 'credits'));
check('POST /courses', 'credits 7 above max', 422, api('POST', $c, $tokenA, [
    'name' => 'Bad', 'code' => $marker.'-Z7', 'credits' => 7,
]), fn (array $r) => errorHasKey($r, 'credits'));
check('POST /courses', 'missing name', 422, api('POST', $c, $tokenA, [
    'code' => $marker.'-Z2', 'credits' => 3,
]), fn (array $r) => errorHasKey($r, 'name'));
check('POST /courses', 'missing code', 422, api('POST', $c, $tokenA, [
    'name' => 'Bad', 'credits' => 3,
]), fn (array $r) => errorHasKey($r, 'code'));
check('POST /courses', 'missing credits', 422, api('POST', $c, $tokenA, [
    'name' => 'Bad', 'code' => $marker.'-Z3',
]), fn (array $r) => errorHasKey($r, 'credits'));

$courseA2 = api('POST', $c, $tokenA, [
    'name' => 'Course Audit Dua',
    'code' => $marker.'-C2',
    'credits' => 1,
]);
$cA2 = (int) ($courseA2['body']['data']['id'] ?? 0);
if ($courseA2['status'] === 201 && $cA2 > 0) {
    $aCourses[$cA2] = ['code' => $marker.'-C2'];
}
check('POST /courses', 'second course for update tests', 201, $courseA2);

$getA = api('GET', $c, $tokenA);
check('GET /courses', 'A list contains A rows only', 200, $getA, function (array $res) use ($cA1, $cB1) {
    if (! bodyHasId($res, $cA1)) {
        return "row {$cA1} missing";
    }

    return bodyHasId($res, $cB1) ? "row {$cB1} leaked to A" : null;
});

$getB = api('GET', $c, $tokenB);
check('GET /courses', 'B list contains B rows only', 200, $getB, function (array $res) use ($cA1, $cB1) {
    if (! bodyHasId($res, $cB1)) {
        return "row {$cB1} missing";
    }

    return bodyHasId($res, $cA1) ? "row {$cA1} leaked to B" : null;
});

check('GET /courses/{id}', 'A reads B course', 404, api('GET', "{$c}/{$cB1}", $tokenA));
check('GET /courses/{id}', 'unknown id', 404, api('GET', "{$c}/999999", $tokenA));

$patch = api('PATCH', "{$c}/{$cA1}", $tokenA, ['name' => 'Course Audit Satu Updated']);
check('PATCH /courses/{id}', 'owner partial update name', 200, $patch, fn (array $r) => fieldEquals($r, 'name', 'Course Audit Satu Updated'));

$getAfter = api('GET', "{$c}/{$cA1}", $tokenA);
check('GET /courses/{id}', 'persistence after update', 200, $getAfter, fn (array $r) => fieldEquals($r, 'name', 'Course Audit Satu Updated'));

check('PATCH /courses/{id}', 'duplicate code same user on update', 422, api('PATCH', "{$c}/{$cA2}", $tokenA, [
    'code' => $code1,
]), fn (array $r) => errorHasKey($r, 'code'));

$courseB2 = api('POST', $c, $tokenB, [
    'name' => 'Course B Dua',
    'code' => $marker.'-CB2',
    'credits' => 2,
]);
$cB2 = (int) ($courseB2['body']['data']['id'] ?? 0);
if ($courseB2['status'] === 201 && $cB2 > 0) {
    $bCourses[$cB2] = ['code' => $marker.'-CB2'];
}
check('POST /courses', 'B second course for cross-code test', 201, $courseB2);

$patchCode = api('PATCH', "{$c}/{$cA2}", $tokenA, ['code' => $marker.'-CB2']);
$aCourses[$cA2]['code'] = $marker.'-CB2';
check('PATCH /courses/{id}', 'update to other users code allowed (unique per user)', 200, $patchCode, function (array $res) use ($marker) {
    return fieldEquals($res, 'code', $marker.'-CB2');
}, 'sanity of per-user unique rule');

$put = api('PUT', "{$c}/{$cA1}", $tokenA, [
    'name' => 'Course Audit Full',
    'code' => $code1,
    'credits' => 5,
]);
check('PUT /courses/{id}', 'owner full update via PUT', 200, $put, function (array $res) {
    $fail = fieldEquals($res, 'name', 'Course Audit Full');
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'credits', 5);
});
$aCourses[$cA1]['code'] = $code1;

check('PATCH /courses/{id}', 'cross-account (B edits A)', 404, api('PATCH', "{$c}/{$cA1}", $tokenB, [
    'name' => 'Hacked',
]));

$untouched = api('GET', "{$c}/{$cA1}", $tokenA);
check('GET /courses/{id}', 'A course untouched after B PATCH', 200, $untouched, fn (array $r) => fieldEquals($r, 'name', 'Course Audit Full'));

check('DELETE /courses/{id}', 'unknown id', 404, api('DELETE', "{$c}/999999", $tokenA));
check('DELETE /courses/{id}', 'cross-account (B deletes A)', 404, api('DELETE', "{$c}/{$cA1}", $tokenB));

$still = api('GET', "{$c}/{$cA1}", $tokenA);
check('GET /courses/{id}', 'A course survives B DELETE', 200, $still, fn (array $r) => fieldEquals($r, 'name', 'Course Audit Full'));

check('DELETE /courses/{id}', 'owner delete', 200, api('DELETE', "{$c}/{$cA1}", $tokenA));
unset($aCourses[$cA1]);
check('GET /courses/{id}', '404 after delete', 404, api('GET', "{$c}/{$cA1}", $tokenA));
$afterDel = api('GET', $c, $tokenA);
check('GET /courses', 'row gone from list after delete', 200, $afterDel, function (array $res) use ($cA1) {
    return bodyHasId($res, $cA1) ? 'deleted course still listed' : null;
});

// ===========================================================================
// TASKS
// ===========================================================================

$t = '/api/tasks';

check('GET /tasks', 'no token', 401, api('GET', $t, null));
check('POST /tasks', 'no token', 401, api('POST', $t, null, [
    'course_id' => 1, 'title' => 'X', 'deadline' => '2027-01-01',
]));

$courseA3 = api('POST', $c, $tokenA, [
    'name' => 'Course Audit Tiga',
    'code' => $marker.'-C3',
    'credits' => 2,
]);
$cA3 = (int) ($courseA3['body']['data']['id'] ?? 0);
if ($courseA3['status'] !== 201 || $cA3 === 0) {
    fwrite(STDERR, "Cannot create A course for tasks: {$courseA3['raw']}\n");
    exit(1);
}
$aCourses[$cA3] = ['code' => $marker.'-C3'];
check('POST /courses', 'support course for task tests', 201, $courseA3);

$deadlineBase = date('Y-m-d H:i:s', time() + 3 * 86400);

$taskA1 = api('POST', $t, $tokenA, [
    'course_id' => $cA3,
    'title' => "{$marker} Task Satu",
    'description' => 'audit task',
    'deadline' => $deadlineBase,
    'priority' => 'high',
    'status' => 'pending',
    'estimated_duration_minutes' => 90,
    'user_id' => 99999,
    'foo' => 'bar',
]);
$tA1 = (int) ($taskA1['body']['data']['id'] ?? 0);
if ($taskA1['status'] === 201 && $tA1 > 0) {
    $aTasks[$tA1] = ['status' => 'pending', 'deadline' => strtotime($deadlineBase), 'course_id' => $cA3, 'title' => "{$marker} Task Satu"];
}
check('POST /tasks', 'valid create + user_id/unknown injection', 201, $taskA1, function (array $res) use ($idA, $cA3) {
    $fail = noUnexpectedFields($res, ['foo']);
    if ($fail !== null) {
        return $fail;
    }
    $fail = fieldEquals($res, 'user_id', $idA);
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'course_id', $cA3);
});

$taskA2 = api('POST', $t, $tokenA, [
    'course_id' => $cA3,
    'title' => "{$marker} Task Tanpa Durasi",
    'deadline' => $deadlineBase,
]);
$tA2 = (int) ($taskA2['body']['data']['id'] ?? 0);
if ($taskA2['status'] === 201 && $tA2 > 0) {
    $aTasks[$tA2] = ['status' => 'pending', 'deadline' => strtotime($deadlineBase), 'course_id' => $cA3, 'title' => "{$marker} Task Tanpa Durasi"];
}
check('POST /tasks', 'estimated_duration omitted stays null', 201, $taskA2, fn (array $r) => fieldEquals($r, 'estimated_duration_minutes', null));

$taskA3 = api('POST', $t, $tokenA, [
    'course_id' => $cA3,
    'title' => "{$marker} Task Durasi Min",
    'deadline' => $deadlineBase,
    'estimated_duration_minutes' => 15,
]);
$tA3 = (int) ($taskA3['body']['data']['id'] ?? 0);
if ($taskA3['status'] === 201 && $tA3 > 0) {
    $aTasks[$tA3] = ['status' => 'pending', 'deadline' => strtotime($deadlineBase), 'course_id' => $cA3, 'title' => "{$marker} Task Durasi Min"];
}
check('POST /tasks', 'estimated_duration 15 (min bound)', 201, $taskA3);

$taskA4 = api('POST', $t, $tokenA, [
    'course_id' => $cA3,
    'title' => "{$marker} Task Durasi Max",
    'deadline' => $deadlineBase,
    'estimated_duration_minutes' => 480,
]);
$tA4 = (int) ($taskA4['body']['data']['id'] ?? 0);
if ($taskA4['status'] === 201 && $tA4 > 0) {
    $aTasks[$tA4] = ['status' => 'pending', 'deadline' => strtotime($deadlineBase), 'course_id' => $cA3, 'title' => "{$marker} Task Durasi Max"];
}
check('POST /tasks', 'estimated_duration 480 (max bound)', 201, $taskA4);

check('POST /tasks', 'estimated_duration 14 below min', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => "{$marker} bad dur low", 'deadline' => $deadlineBase, 'estimated_duration_minutes' => 14,
]), fn (array $r) => errorHasKey($r, 'estimated_duration_minutes'));
check('POST /tasks', 'estimated_duration 481 above max', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => "{$marker} bad dur high", 'deadline' => $deadlineBase, 'estimated_duration_minutes' => 481,
]), fn (array $r) => errorHasKey($r, 'estimated_duration_minutes'));
check('POST /tasks', 'estimated_duration non-integer', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => "{$marker} bad dur type", 'deadline' => $deadlineBase, 'estimated_duration_minutes' => 'abc',
]), fn (array $r) => errorHasKey($r, 'estimated_duration_minutes'));

check('POST /tasks', 'missing course_id', 422, api('POST', $t, $tokenA, [
    'title' => "{$marker} no course", 'deadline' => $deadlineBase,
]), fn (array $r) => errorHasKey($r, 'course_id'));
check('POST /tasks', 'foreign course_id (B course)', 422, api('POST', $t, $tokenA, [
    'course_id' => $cB1, 'title' => "{$marker} foreign course", 'deadline' => $deadlineBase,
]), fn (array $r) => errorHasKey($r, 'course_id'));
check('POST /tasks', 'missing title', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'deadline' => $deadlineBase,
]), fn (array $r) => errorHasKey($r, 'title'));
check('POST /tasks', 'missing deadline', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => "{$marker} no deadline",
]), fn (array $r) => errorHasKey($r, 'deadline'));
check('POST /tasks', 'deadline not a date', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => "{$marker} bad deadline", 'deadline' => 'not-a-date',
]), fn (array $r) => errorHasKey($r, 'deadline'));
check('POST /tasks', 'deadline impossible date 2027-02-30', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => "{$marker} impossible deadline", 'deadline' => '2027-02-30',
]), fn (array $r) => errorHasKey($r, 'deadline'));
check('POST /tasks', 'invalid status', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => "{$marker} bad status", 'deadline' => $deadlineBase, 'status' => 'invalid_status',
]), fn (array $r) => errorHasKey($r, 'status'));
check('POST /tasks', 'invalid priority', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => "{$marker} bad priority", 'deadline' => $deadlineBase, 'priority' => 'urgent',
]), fn (array $r) => errorHasKey($r, 'priority'));

check('POST /tasks', 'duplicate title same course', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => "{$marker} Task Satu", 'deadline' => $deadlineBase,
]), fn (array $r) => errorHasKey($r, 'title'));
check('POST /tasks', 'duplicate title different capitalization', 422, api('POST', $t, $tokenA, [
    'course_id' => $cA3, 'title' => strtolower("{$marker} Task Satu"), 'deadline' => $deadlineBase,
]), fn (array $r) => errorHasKey($r, 'title'));

check('GET /tasks', 'A list contains A tasks only', 200, api('GET', $t, $tokenA), function (array $res) use ($tA1) {
    return bodyHasId($res, $tA1) ? null : "task {$tA1} missing";
});

check('GET /tasks/{id}', 'owner detail', 200, api('GET', "{$t}/{$tA1}", $tokenA), fn (array $r) => fieldEquals($r, 'title', "{$marker} Task Satu"));

$taskB1 = api('POST', $t, $tokenB, [
    'course_id' => $cB1,
    'title' => "{$marker} Task B",
    'deadline' => $deadlineBase,
    'status' => 'in_progress',
]);
$tB1 = (int) ($taskB1['body']['data']['id'] ?? 0);
if ($taskB1['status'] === 201 && $tB1 > 0) {
    $bTasks[$tB1] = ['status' => 'in_progress', 'deadline' => strtotime($deadlineBase), 'course_id' => $cB1, 'title' => "{$marker} Task B"];
}
check('POST /tasks', 'B creates own task', 201, $taskB1);

check('GET /tasks/{id}', 'A reads B task', 404, api('GET', "{$t}/{$tB1}", $tokenA));
check('GET /tasks', 'B tasks do not leak to A', 200, api('GET', $t, $tokenA), function (array $res) use ($tB1) {
    return bodyHasId($res, $tB1) ? "task {$tB1} leaked to A" : null;
});

$patchT = api('PATCH', "{$t}/{$tA1}", $tokenA, [
    'title' => "{$marker} Task Satu Updated",
    'status' => 'in_progress',
]);
check('PATCH /tasks/{id}', 'owner update title+status', 200, $patchT, function (array $res) use ($marker) {
    $fail = fieldEquals($res, 'title', "{$marker} Task Satu Updated");
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'status', 'in_progress');
});
$aTasks[$tA1]['status'] = 'in_progress';

check('GET /tasks/{id}', 'persistence after update', 200, api('GET', "{$t}/{$tA1}", $tokenA), function (array $res) use ($marker) {
    $fail = fieldEquals($res, 'title', "{$marker} Task Satu Updated");
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'status', 'in_progress');
});

$patchNull = api('PATCH', "{$t}/{$tA1}", $tokenA, ['estimated_duration_minutes' => null]);
check('PATCH /tasks/{id}', 'set estimated_duration null', 200, $patchNull, fn (array $r) => fieldEquals($r, 'estimated_duration_minutes', null));

check('PATCH /tasks/{id}', 'foreign course_id rejected', 422, api('PATCH', "{$t}/{$tA1}", $tokenA, [
    'course_id' => $cB1,
]), fn (array $r) => errorHasKey($r, 'course_id'));

check('PATCH /tasks/{id}', 'cross-account (B edits A)', 404, api('PATCH', "{$t}/{$tA1}", $tokenB, [
    'title' => 'Hacked task',
]));

$taskUntouched = api('GET', "{$t}/{$tA1}", $tokenA);
check('GET /tasks/{id}', 'A task untouched after B PATCH', 200, $taskUntouched, function (array $res) use ($marker) {
    $fail = fieldEquals($res, 'title', "{$marker} Task Satu Updated");
    if ($fail !== null) {
        return $fail;
    }

    return fieldEquals($res, 'status', 'in_progress');
});

check('DELETE /tasks/{id}', 'unknown id', 404, api('DELETE', "{$t}/999999", $tokenA));
check('DELETE /tasks/{id}', 'cross-account (B deletes A)', 404, api('DELETE', "{$t}/{$tA1}", $tokenB));
check('GET /tasks/{id}', 'A task survives B DELETE', 200, api('GET', "{$t}/{$tA1}", $tokenA));

check('DELETE /tasks/{id}', 'owner delete', 200, api('DELETE', "{$t}/{$tA1}", $tokenA));
unset($aTasks[$tA1]);
check('GET /tasks/{id}', '404 after delete', 404, api('GET', "{$t}/{$tA1}", $tokenA));

// Course delete cascades tasks
$courseAx = api('POST', $c, $tokenA, [
    'name' => 'Course Audit Cascade',
    'code' => $marker.'-CX',
    'credits' => 1,
]);
$cAx = (int) ($courseAx['body']['data']['id'] ?? 0);
if ($courseAx['status'] === 201 && $cAx > 0) {
    $aCourses[$cAx] = ['code' => $marker.'-CX'];
}
check('POST /courses', 'support course for cascade test', 201, $courseAx);

$taskCascade = api('POST', $t, $tokenA, [
    'course_id' => $cAx,
    'title' => "{$marker} Task Cascade",
    'deadline' => $deadlineBase,
]);
$tCascade = (int) ($taskCascade['body']['data']['id'] ?? 0);
if ($taskCascade['status'] === 201 && $tCascade > 0) {
    $aTasks[$tCascade] = ['status' => 'pending', 'deadline' => strtotime($deadlineBase), 'course_id' => $cAx, 'title' => "{$marker} Task Cascade"];
}
check('POST /tasks', 'task in cascade course', 201, $taskCascade);

check('DELETE /courses/{id}', 'delete course cascades tasks', 200, api('DELETE', "{$c}/{$cAx}", $tokenA));
unset($aCourses[$cAx], $aTasks[$tCascade]);
check('GET /tasks/{id}', 'task gone after course delete', 404, api('GET', "{$t}/{$tCascade}", $tokenA));

// ===========================================================================
// ANALYSIS — controlled data, expected values computed independently
// ===========================================================================

$w = '/api/analysis/workload';
$dr = '/api/analysis/deadline-risk';

check('GET /analysis/workload', 'no token', 401, api('GET', $w, null));
check('GET /analysis/deadline-risk', 'no token', 401, api('GET', $dr, null));

$nowTs = time();
$analysisSpec = [
    ['key' => 'aOverdue', 'title' => "{$marker} analysis overdue", 'deadline' => $nowTs - 86400, 'status' => 'pending'],
    ['key' => 'aToday', 'title' => "{$marker} analysis today", 'deadline' => $nowTs + 3 * 3600, 'status' => 'pending'],
    ['key' => 'aTomorrow', 'title' => "{$marker} analysis tomorrow", 'deadline' => $nowTs + 86400 + 43200, 'status' => 'pending'],
    ['key' => 'aPlus2', 'title' => "{$marker} analysis plus2", 'deadline' => $nowTs + 2 * 86400 + 43200, 'status' => 'pending'],
    ['key' => 'aPlus3', 'title' => "{$marker} analysis plus3", 'deadline' => $nowTs + 3 * 86400 + 43200, 'status' => 'pending'],
    ['key' => 'aCompleted', 'title' => "{$marker} analysis completed", 'deadline' => $nowTs - 2 * 86400, 'status' => 'completed'],
    ['key' => 'aInProgress', 'title' => "{$marker} analysis in progress", 'deadline' => $nowTs + 4 * 86400 + 43200, 'status' => 'in_progress'],
];
$analysisIds = [];
foreach ($analysisSpec as $spec) {
    $res = api('POST', $t, $tokenA, [
        'course_id' => $cA3,
        'title' => $spec['title'],
        'deadline' => date('Y-m-d H:i:s', $spec['deadline']),
        'status' => $spec['status'],
    ]);
    $id = (int) ($res['body']['data']['id'] ?? 0);
    if ($res['status'] === 201 && $id > 0) {
        $analysisIds[$spec['key']] = $id;
        $aTasks[$id] = [
            'status' => $spec['status'],
            'deadline' => $spec['deadline'],
            'course_id' => $cA3,
            'title' => $spec['title'],
        ];
    }
    check('POST /tasks', 'analysis fixture '.$spec['key'], 201, $res);
}
if (count($analysisIds) !== count($analysisSpec)) {
    fwrite(STDERR, 'Analysis fixtures incomplete: '.json_encode($analysisIds)."\n");
    exit(1);
}

// --- expected workload (independent computation) ---
$expectedWorkload = [
    'total_courses' => count($aCourses),
    'pending_tasks' => count(array_filter($aTasks, fn ($x) => $x['status'] === 'pending')),
    'in_progress_tasks' => count(array_filter($aTasks, fn ($x) => $x['status'] === 'in_progress')),
    'completed_tasks' => count(array_filter($aTasks, fn ($x) => $x['status'] === 'completed')),
    'overdue_tasks' => count(array_filter($aTasks, fn ($x) => $x['status'] !== 'completed' && $x['deadline'] < $nowTs)),
];

$workloadRes = api('GET', $w, $tokenA);
check('GET /analysis/workload', 'counts match independent computation', 200, $workloadRes, function (array $res) use ($expectedWorkload) {
    $diffs = [];
    foreach ($expectedWorkload as $field => $expected) {
        $actual = $res['body']['data'][$field] ?? '__missing__';
        if ($actual !== $expected) {
            $diffs[] = "{$field}: actual {$actual} expected {$expected}";
        }
    }

    return $diffs === [] ? null : implode('; ', $diffs);
});

// --- expected deadline risk (independent computation) ---
$expectedRisk = [];
foreach ($aTasks as $id => $task) {
    if ($task['status'] === 'completed') {
        continue;
    }
    $daysLeft = (int) ((strtotime(date('Y-m-d', $task['deadline'])) - strtotime(date('Y-m-d', $nowTs))) / 86400);
    $risk = $task['deadline'] < $nowTs ? 'overdue' : ($daysLeft <= 2 ? 'high' : 'low');
    $expectedRisk[(int) $id] = ['risk' => $risk, 'days_left' => $daysLeft];
}
$expectedOrder = array_keys($expectedRisk);
usort($expectedOrder, function ($a, $b) use ($aTasks) {
    return $aTasks[$a]['deadline'] <=> $aTasks[$b]['deadline'];
});

$riskRes = api('GET', $dr, $tokenA);
$riskCheck = function (array $res) use ($expectedRisk, $expectedOrder): ?string {
    $data = $res['body']['data'] ?? null;
    if (! is_array($data)) {
        return 'data not array';
    }
    $actualIds = array_map(fn ($row) => (int) ($row['id'] ?? 0), $data);
    if ($actualIds !== $expectedOrder) {
        return 'order/set mismatch: actual '.implode(',', $actualIds).' expected '.implode(',', $expectedOrder);
    }
    foreach ($data as $row) {
        $exp = $expectedRisk[(int) $row['id']] ?? null;
        if ($exp === null) {
            return 'unexpected id '.$row['id'];
        }
        if (($row['risk'] ?? null) !== $exp['risk']) {
            return 'id '.$row['id'].' risk actual '.($row['risk'] ?? 'null').' expected '.$exp['risk'];
        }
        if ((int) ($row['days_left'] ?? -999) !== $exp['days_left']) {
            return 'id '.$row['id'].' days_left actual '.($row['days_left'] ?? 'null').' expected '.$exp['days_left'];
        }
    }

    return null;
};
check('GET /analysis/deadline-risk', 'risk+days_left match independent computation', 200, $riskRes, $riskCheck);

// --- isolation: B must not see A data ---
$expectedWorkloadB = [
    'total_courses' => count($bCourses),
    'pending_tasks' => count(array_filter($bTasks, fn ($x) => $x['status'] === 'pending')),
    'in_progress_tasks' => count(array_filter($bTasks, fn ($x) => $x['status'] === 'in_progress')),
    'completed_tasks' => count(array_filter($bTasks, fn ($x) => $x['status'] === 'completed')),
    'overdue_tasks' => count(array_filter($bTasks, fn ($x) => $x['status'] !== 'completed' && $x['deadline'] < $nowTs)),
];
$workloadB = api('GET', $w, $tokenB);
check('GET /analysis/workload', 'B counts exclude A data', 200, $workloadB, function (array $res) use ($expectedWorkloadB) {
    $diffs = [];
    foreach ($expectedWorkloadB as $field => $expected) {
        $actual = $res['body']['data'][$field] ?? '__missing__';
        if ($actual !== $expected) {
            $diffs[] = "{$field}: actual {$actual} expected {$expected}";
        }
    }

    return $diffs === [] ? null : implode('; ', $diffs);
});

$riskB = api('GET', $dr, $tokenB);
$expectedRiskB = [];
foreach ($bTasks as $id => $task) {
    if ($task['status'] === 'completed') {
        continue;
    }
    $daysLeft = (int) ((strtotime(date('Y-m-d', $task['deadline'])) - strtotime(date('Y-m-d', $nowTs))) / 86400);
    $expectedRiskB[(int) $id] = $task['deadline'] < $nowTs ? 'overdue' : ($daysLeft <= 2 ? 'high' : 'low');
}
check('GET /analysis/deadline-risk', 'B list excludes A tasks', 200, $riskB, function (array $res) use ($expectedRiskB, $aTasks) {
    $data = $res['body']['data'] ?? [];
    if (! is_array($data)) {
        return 'data not array';
    }
    foreach ($data as $row) {
        $id = (int) ($row['id'] ?? 0);
        if (isset($aTasks[$id])) {
            return "A task {$id} leaked to B";
        }
        if (! isset($expectedRiskB[$id])) {
            return "unexpected id {$id}";
        }
        if (($row['risk'] ?? null) !== $expectedRiskB[$id]) {
            return "id {$id} risk actual ".($row['risk'] ?? 'null').' expected '.$expectedRiskB[$id];
        }
    }
    if (count($data) !== count($expectedRiskB)) {
        return 'count actual '.count($data).' expected '.count($expectedRiskB);
    }

    return null;
});

// --- boundary probes: overdue/exact-time behavior (recorded, not asserted) ---
$boundaryNote = sprintf(
    'now=%s UTC | overdue fixture deadline=%s | today fixture deadline=%s',
    date('Y-m-d H:i:s', $nowTs),
    date('Y-m-d H:i:s', $nowTs - 86400),
    date('Y-m-d H:i:s', $nowTs + 3 * 3600)
);
$rows[] = [
    'GET /analysis/*',
    'boundary probe (info)',
    '-',
    '-',
    'INFO',
    $boundaryNote,
];

// ===========================================================================
// Cleanup rows this run created + logout
// ===========================================================================

foreach (array_keys($bTasks) as $id) {
    api('DELETE', "{$t}/{$id}", $tokenB);
}
foreach (array_keys($aTasks) as $id) {
    api('DELETE', "{$t}/{$id}", $tokenA);
}
foreach (array_keys($bCourses) as $id) {
    api('DELETE', "{$c}/{$id}", $tokenB);
}
foreach (array_keys($aCourses) as $id) {
    api('DELETE', "{$c}/{$id}", $tokenA);
}
api('POST', '/api/auth/logout', $tokenA);
api('POST', '/api/auth/logout', $tokenB);
$cacheFile = sys_get_temp_dir().'/bebankuliah_http_tokens.json';
if (is_file($cacheFile)) {
    @unlink($cacheFile);
}

// ===========================================================================
// Report
// ===========================================================================

echo "Base URL: {$baseUrl}\n";
echo "Marker: {$marker}\n\n";
echo "| Endpoint | Skenario | Expected | Actual HTTP | Hasil | Catatan |\n";
echo "|---|---|---|---|---|---|\n";
$pass = 0;
$fail = 0;
foreach ($rows as [$endpoint, $scenario, $expected, $actual, $result, $note]) {
    if ($result === 'PASS') {
        $pass++;
    } elseif ($result === 'FAIL') {
        $fail++;
    }
    echo "| `{$endpoint}` | {$scenario} | {$expected} | {$actual} | {$result} | {$note} |\n";
}
echo "\nTotal: ".($pass + $fail)." | PASS: {$pass} | FAIL: {$fail}\n";

echo "\n=== Analysis expected vs actual ===\n";
echo 'WORKLOAD expected: '.json_encode($expectedWorkload)."\n";
echo 'WORKLOAD actual:   '.json_encode($workloadRes['body']['data'] ?? null)."\n";
echo 'WORKLOAD B expected: '.json_encode($expectedWorkloadB)."\n";
echo 'WORKLOAD B actual:   '.json_encode($workloadB['body']['data'] ?? null)."\n";
$riskActual = [];
foreach (($riskRes['body']['data'] ?? []) as $row) {
    $riskActual[] = [
        'id' => $row['id'],
        'risk' => $row['risk'],
        'days_left' => $row['days_left'],
    ];
}
$riskExpectedOrdered = [];
foreach ($expectedOrder as $id) {
    $riskExpectedOrdered[] = ['id' => $id, 'risk' => $expectedRisk[$id]['risk'], 'days_left' => $expectedRisk[$id]['days_left']];
}
echo 'DEADLINE-RISK expected: '.json_encode($riskExpectedOrdered)."\n";
echo 'DEADLINE-RISK actual:   '.json_encode($riskActual)."\n";
echo 'DEADLINE-RISK B expected: '.json_encode(array_map(fn ($id) => ['id' => $id, 'risk' => $expectedRiskB[$id]], array_keys($expectedRiskB)))."\n";
echo 'DEADLINE-RISK B actual:   '.json_encode(array_map(fn ($r) => ['id' => $r['id'], 'risk' => $r['risk']], $riskB['body']['data'] ?? []))."\n";

exit($fail > 0 ? 1 : 0);
