<?php
declare(strict_types=1);

require_once __DIR__ . '/servers.php';

/**
 * 수집 행을 한국 시간 90일 막대와 장애 구간으로 집계한다.
 * 데이터베이스와 소켓을 열지 않는다.
 */

const HISTORY_DAYS = 90;
const HISTORY_INCIDENT_GAP_SECONDS = 600;
const HISTORY_INCIDENT_MIN_SAMPLES = 2;

function history_parse_utc(string $value): DateTimeImmutable
{
    return new DateTimeImmutable($value, new DateTimeZone('UTC'));
}

function history_is_online(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value)) {
        return $value === 1;
    }
    if (is_string($value)) {
        return $value === '1';
    }
    return false;
}

function history_seoul_day(DateTimeImmutable $instant): string
{
    return $instant->setTimezone(new DateTimeZone('Asia/Seoul'))->format('Y-m-d');
}

/** @return list<string> 오늘을 포함한 한국 시간 날짜. 오래된 날이 앞이다. */
function history_window_dates(DateTimeImmutable $now): array
{
    $end = $now->setTimezone(new DateTimeZone('Asia/Seoul'))->setTime(0, 0, 0);
    $day = $end->modify('-' . (HISTORY_DAYS - 1) . ' days');
    $dates = [];
    for ($i = 0; $i < HISTORY_DAYS; $i++) {
        $dates[] = $day->format('Y-m-d');
        $day = $day->modify('+1 day');
    }
    return $dates;
}

function history_window_start_utc(DateTimeImmutable $now): DateTimeImmutable
{
    $dates = history_window_dates($now);
    return (new DateTimeImmutable($dates[0] . ' 00:00:00', new DateTimeZone('Asia/Seoul')))
        ->setTimezone(new DateTimeZone('UTC'));
}

/**
 * 기록 조회 시작 시각. 90일 범위 첫 샘플이 범위 밖 샘플과 이어진 장애인지 판단하도록
 * 장애 간격만큼 앞의 샘플까지 읽는다. 가동률 집계에는 쓰지 않는다.
 */
function history_incident_lookback_start_utc(DateTimeImmutable $now): DateTimeImmutable
{
    return history_window_start_utc($now)->modify('-' . HISTORY_INCIDENT_GAP_SECONDS . ' seconds');
}

function history_uptime_percent(int $online, int $samples): ?float
{
    if ($samples <= 0) {
        return null;
    }
    return ($online / $samples) * 100;
}

/**
 * 확인된 오프라인이 없는 날에 순간 끊김이 있으면 연두(lime)다.
 * 확인된 오프라인이 있으면 순간 끊김과 무관하게 가동률로 노랑과 빨강을 가른다.
 */
function history_color(int $samples, int $online, int $blips = 0): string
{
    if ($samples <= 0) {
        return $blips > 0 ? 'lime' : 'gray';
    }
    if ($online === $samples) {
        return $blips > 0 ? 'lime' : 'green';
    }
    $uptime = history_uptime_percent($online, $samples);
    if ($uptime !== null && $uptime >= 90.0) {
        return 'yellow';
    }
    return 'red';
}

/** @param list<mixed> $values */
function history_average_ping(array $values): ?float
{
    $total = 0.0;
    $count = 0;
    foreach ($values as $value) {
        if ($value === null) {
            continue;
        }
        $total += (float) $value;
        $count++;
    }
    if ($count === 0) {
        return null;
    }
    return $total / $count;
}

/**
 * @param list<array<string, mixed>> $checks 순간 끊김 샘플은 빼고 넘긴다.
 * @param array<string, int> $blipsByDay 한국 시간 날짜별 순간 끊김 수
 * @return list<array{date: string, samples: int, online: int, blips: int, uptime: ?float, avg_ping: ?float, color: string}>
 */
function history_bucket_days(array $checks, DateTimeImmutable $now, array $blipsByDay = []): array
{
    $groups = [];
    foreach (history_window_dates($now) as $date) {
        $groups[$date] = ['online' => 0, 'samples' => 0, 'pings' => []];
    }

    foreach ($checks as $check) {
        $at = history_parse_utc((string) $check['checked_at']);
        $day = history_seoul_day($at);
        if (!isset($groups[$day])) {
            continue;
        }
        $groups[$day]['samples']++;
        if (history_is_online($check['online'] ?? false)) {
            $groups[$day]['online']++;
        }
        $groups[$day]['pings'][] = $check['ping_ms'] ?? null;
    }

    $days = [];
    foreach ($groups as $date => $group) {
        $blips = (int) ($blipsByDay[$date] ?? 0);
        $days[] = [
            'date' => $date,
            'samples' => $group['samples'],
            'online' => $group['online'],
            'blips' => $blips,
            'uptime' => history_uptime_percent($group['online'], $group['samples']),
            'avg_ping' => history_average_ping($group['pings']),
            'color' => history_color($group['samples'], $group['online'], $blips),
        ];
    }
    return $days;
}

/**
 * 오프라인이 이어지고 맞닿은 샘플 간격이 10분 이하인 샘플들을 한 구간으로 묶는다.
 *
 * @param list<array<string, mixed>> $checks
 * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable, samples: int}>
 */
function history_offline_runs(array $checks): array
{
    $items = [];
    foreach ($checks as $check) {
        $items[] = [
            'at' => history_parse_utc((string) $check['checked_at']),
            'online' => history_is_online($check['online'] ?? false),
        ];
    }
    usort($items, static function (array $a, array $b): int {
        return $a['at'] <=> $b['at'];
    });

    $runs = [];
    $current = null;
    $previousAt = null;

    foreach ($items as $item) {
        if ($item['online']) {
            if ($current !== null) {
                $runs[] = $current;
                $current = null;
            }
            $previousAt = $item['at'];
            continue;
        }

        $gap = $previousAt === null ? null : $item['at']->getTimestamp() - $previousAt->getTimestamp();
        $continues = $current !== null && $gap !== null && $gap <= HISTORY_INCIDENT_GAP_SECONDS;
        if ($continues) {
            $current['end'] = $item['at'];
            $current['samples']++;
        } else {
            if ($current !== null) {
                $runs[] = $current;
            }
            $current = ['start' => $item['at'], 'end' => $item['at'], 'samples' => 1];
        }
        $previousAt = $item['at'];
    }
    if ($current !== null) {
        $runs[] = $current;
    }
    return $runs;
}

function history_format_utc(DateTimeImmutable $instant): string
{
    return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/**
 * 오프라인 샘플이 2개 이상 이어진 구간만 장애다.
 * 길이는 첫 샘플부터 마지막 샘플까지이며, 그 뒤의 빈 시간이나 현재 시각까지 늘리지 않는다.
 *
 * @param list<array<string, mixed>> $checks
 * @return list<array{start: string, end: string, duration_seconds: int}>
 */
function history_incidents(array $checks): array
{
    $incidents = [];
    foreach (history_offline_runs($checks) as $run) {
        if ($run['samples'] < HISTORY_INCIDENT_MIN_SAMPLES) {
            continue;
        }
        $incidents[] = [
            'start' => history_format_utc($run['start']),
            'end' => history_format_utc($run['end']),
            'duration_seconds' => $run['end']->getTimestamp() - $run['start']->getTimestamp(),
        ];
    }
    usort($incidents, static function (array $a, array $b): int {
        return strcmp($b['start'], $a['start']);
    });
    return $incidents;
}

/**
 * 앞뒤 샘플과 이어지지 않은 오프라인 샘플 하나는 순간 끊김이다.
 * 길이를 알 수 없고 실제로 끊겼는지도 확인되지 않아 장애와 가동률에 넣지 않는다.
 *
 * @param list<array<string, mixed>> $checks
 * @return list<array{at: string}>
 */
function history_blips(array $checks): array
{
    $blips = [];
    foreach (history_offline_runs($checks) as $run) {
        if ($run['samples'] >= HISTORY_INCIDENT_MIN_SAMPLES) {
            continue;
        }
        $blips[] = ['at' => history_format_utc($run['start'])];
    }
    usort($blips, static function (array $a, array $b): int {
        return strcmp($b['at'], $a['at']);
    });
    return $blips;
}

/**
 * 범위 앞 샘플은 범위 안 첫 샘플이 장애나 순간 끊김인지 가르는 데만 쓴다.
 * 순간 끊김 샘플은 가동률과 샘플 수에서 빼고 날짜별 개수로만 센다.
 *
 * @param list<array<string, mixed>> $checks
 * @return array{
 *   days: list<array{date: string, samples: int, online: int, blips: int, uptime: ?float, avg_ping: ?float, color: string}>,
 *   uptime: ?float,
 *   last_checked_at: ?string,
 *   incidents: list<array{start: string, end: string, duration_seconds: int}>,
 *   blips: list<array{at: string}>,
 *   empty: bool
 * }
 */
function history_summarize(array $checks, DateTimeImmutable $now): array
{
    $window = array_flip(history_window_dates($now));
    $windowStart = history_window_start_utc($now);
    $lookbackStart = history_incident_lookback_start_utc($now);
    $lookback = [];
    $inWindow = [];
    $last = null;
    foreach ($checks as $check) {
        $at = history_parse_utc((string) $check['checked_at']);
        if (!isset($window[history_seoul_day($at)])) {
            if ($at >= $lookbackStart && $at < $windowStart) {
                $lookback[] = $check;
            }
            continue;
        }
        $inWindow[] = $check;
        $stamp = history_format_utc($at);
        if ($last === null || $stamp > $last) {
            $last = $stamp;
        }
    }

    $judged = array_merge($lookback, $inWindow);
    $windowStartText = history_format_utc($windowStart);
    $incidents = array_values(array_filter(
        history_incidents($judged),
        static function (array $incident) use ($windowStartText): bool {
            return $incident['end'] >= $windowStartText;
        }
    ));
    $blips = array_values(array_filter(
        history_blips($judged),
        static function (array $blip) use ($windowStartText): bool {
            return $blip['at'] >= $windowStartText;
        }
    ));

    $blipAt = [];
    foreach ($blips as $blip) {
        $blipAt[$blip['at']] = true;
    }
    $confirmed = [];
    $blipsByDay = [];
    $samples = 0;
    $online = 0;
    foreach ($inWindow as $check) {
        $at = history_parse_utc((string) $check['checked_at']);
        $isOnline = history_is_online($check['online'] ?? false);
        if (!$isOnline && isset($blipAt[history_format_utc($at)])) {
            $day = history_seoul_day($at);
            $blipsByDay[$day] = ($blipsByDay[$day] ?? 0) + 1;
            continue;
        }
        $confirmed[] = $check;
        $samples++;
        if ($isOnline) {
            $online++;
        }
    }

    return [
        'days' => history_bucket_days($confirmed, $now, $blipsByDay),
        'uptime' => history_uptime_percent($online, $samples),
        'last_checked_at' => $last,
        'incidents' => $incidents,
        'blips' => $blips,
        'empty' => $inWindow === [],
    ];
}

/**
 * 서버 id별로 기존 집계를 한 번씩 호출한다.
 *
 * @param list<array<string, mixed>> $checks
 * @param list<array{host: string, port: int, name?: string}> $servers
 * @return list<array{
 *   id: int,
 *   host: string,
 *   port: int,
 *   name: string,
 *   days: list<array{date: string, samples: int, online: int, blips: int, uptime: ?float, avg_ping: ?float, color: string}>,
 *   uptime: ?float,
 *   last_checked_at: ?string,
 *   incidents: list<array{start: string, end: string, duration_seconds: int}>,
 *   blips: list<array{at: string}>,
 *   empty: bool
 * }>
 */
function history_summarize_servers(array $checks, array $servers, DateTimeImmutable $now): array
{
    $groups = [];
    foreach ($servers as $index => $server) {
        $groups[$index] = [];
    }

    foreach ($checks as $check) {
        $serverId = null;
        if (array_key_exists('server_id', $check) && $check['server_id'] !== null && $check['server_id'] !== '') {
            $serverId = (int) $check['server_id'];
        }
        $resolved = servers_resolve_id($serverId, $servers);
        if ($resolved === null) {
            continue;
        }
        foreach ($servers as $index => $server) {
            if (isset($server['id']) && (int) $server['id'] === $resolved) {
                $groups[$index][] = $check;
                break;
            }
        }
    }

    $summaries = [];
    foreach ($servers as $index => $server) {
        $summary = history_summarize($groups[$index], $now);
        $summaries[] = [
            'id' => isset($server['id']) ? (int) $server['id'] : 0,
            'host' => (string) $server['host'],
            'port' => (int) $server['port'],
            'name' => (string) ($server['name'] ?? ''),
            'days' => $summary['days'],
            'uptime' => $summary['uptime'],
            'last_checked_at' => $summary['last_checked_at'],
            'incidents' => $summary['incidents'],
            'blips' => $summary['blips'],
            'empty' => $summary['empty'],
        ];
    }
    return $summaries;
}
