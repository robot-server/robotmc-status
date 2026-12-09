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
 * 기록 행을 한 번만 파싱해 시각순으로 정렬한다. 같은 시각은 들어온 순서를 지킨다.
 *
 * @param list<array<string, mixed>> $checks
 * @return list<array{at: DateTimeImmutable, ts: int, online: bool, ping: mixed}>
 */
function history_parse_items(array $checks): array
{
    $items = [];
    foreach ($checks as $check) {
        $at = history_parse_utc((string) $check['checked_at']);
        $items[] = [
            'at' => $at,
            'ts' => $at->getTimestamp(),
            'online' => history_is_online($check['online'] ?? false),
            'ping' => $check['ping_ms'] ?? null,
        ];
    }
    usort($items, static function (array $a, array $b): int {
        return $a['ts'] <=> $b['ts'];
    });
    return $items;
}

/**
 * @param list<string> $dates
 * @return array<string, array{online: int, samples: int, pings: list<mixed>}>
 */
function history_day_groups(array $dates): array
{
    $groups = [];
    foreach ($dates as $date) {
        $groups[$date] = ['online' => 0, 'samples' => 0, 'pings' => []];
    }
    return $groups;
}

/**
 * @param array<string, array{online: int, samples: int, pings: list<mixed>}> $groups
 * @param array<string, int> $blipsByDay 한국 시간 날짜별 순간 끊김 수
 * @return list<array{date: string, samples: int, online: int, blips: int, uptime: ?float, avg_ping: ?float, color: string}>
 */
function history_days_from_groups(array $groups, array $blipsByDay): array
{
    $days = [];
    foreach ($groups as $date => $group) {
        $blips = (int) ($blipsByDay[$date] ?? 0);
        $days[] = [
            'date' => (string) $date,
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
 * @param list<array<string, mixed>> $checks 순간 끊김 샘플은 빼고 넘긴다.
 * @param array<string, int> $blipsByDay 한국 시간 날짜별 순간 끊김 수
 * @return list<array{date: string, samples: int, online: int, blips: int, uptime: ?float, avg_ping: ?float, color: string}>
 */
function history_bucket_days(array $checks, DateTimeImmutable $now, array $blipsByDay = []): array
{
    $groups = history_day_groups(history_window_dates($now));
    foreach (history_parse_items($checks) as $item) {
        $day = history_seoul_day($item['at']);
        if (!isset($groups[$day])) {
            continue;
        }
        $groups[$day]['samples']++;
        if ($item['online']) {
            $groups[$day]['online']++;
        }
        $groups[$day]['pings'][] = $item['ping'];
    }
    return history_days_from_groups($groups, $blipsByDay);
}

/**
 * 오프라인이 이어지고 맞닿은 샘플 간격이 10분 이하인 샘플들을 한 구간으로 묶는다.
 * members는 구간에 든 샘플의 $items 인덱스다.
 *
 * @param list<array{at: DateTimeImmutable, ts: int, online: bool}> $items 시각순으로 정렬된 샘플
 * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable, samples: int, members: list<int>}>
 */
function history_runs_of_items(array $items): array
{
    $runs = [];
    $current = null;
    $previousTs = null;

    foreach ($items as $index => $item) {
        if ($item['online']) {
            if ($current !== null) {
                $runs[] = $current;
                $current = null;
            }
            $previousTs = $item['ts'];
            continue;
        }

        $continues = $current !== null
            && $previousTs !== null
            && $item['ts'] - $previousTs <= HISTORY_INCIDENT_GAP_SECONDS;
        if ($continues) {
            $current['end'] = $item['at'];
            $current['samples']++;
            $current['members'][] = $index;
        } else {
            if ($current !== null) {
                $runs[] = $current;
            }
            $current = ['start' => $item['at'], 'end' => $item['at'], 'samples' => 1, 'members' => [$index]];
        }
        $previousTs = $item['ts'];
    }
    if ($current !== null) {
        $runs[] = $current;
    }
    return $runs;
}

/**
 * @param list<array<string, mixed>> $checks
 * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable, samples: int, members: list<int>}>
 */
function history_offline_runs(array $checks): array
{
    return history_runs_of_items(history_parse_items($checks));
}

function history_format_utc(DateTimeImmutable $instant): string
{
    return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/**
 * @param array{start: DateTimeImmutable, end: DateTimeImmutable} $run
 * @return array{start: string, end: string, duration_seconds: int}
 */
function history_incident_from_run(array $run): array
{
    return [
        'start' => history_format_utc($run['start']),
        'end' => history_format_utc($run['end']),
        'duration_seconds' => $run['end']->getTimestamp() - $run['start']->getTimestamp(),
    ];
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
        if ($run['samples'] >= HISTORY_INCIDENT_MIN_SAMPLES) {
            $incidents[] = history_incident_from_run($run);
        }
    }
    return array_reverse($incidents);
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
        if ($run['samples'] < HISTORY_INCIDENT_MIN_SAMPLES) {
            $blips[] = ['at' => history_format_utc($run['start'])];
        }
    }
    return array_reverse($blips);
}

/**
 * 기록을 한 번 파싱하고 오프라인 구간도 한 번만 계산해 장애, 순간 끊김, 날짜 막대에 같이 쓴다.
 * 범위 앞 샘플은 범위 안 첫 샘플이 장애나 순간 끊김인지 가르는 데만 쓴다.
 * 순간 끊김은 시각이 아니라 행 단위로 가려, 같은 초의 다른 행을 함께 빼지 않는다.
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
    $dates = history_window_dates($now);
    $window = array_flip($dates);
    $windowStartTs = history_window_start_utc($now)->getTimestamp();
    $lookbackTs = history_incident_lookback_start_utc($now)->getTimestamp();

    $items = [];
    foreach (history_parse_items($checks) as $item) {
        if ($item['ts'] >= $windowStartTs) {
            $day = history_seoul_day($item['at']);
            if (!isset($window[$day])) {
                continue;
            }
            $item['day'] = $day;
        } elseif ($item['ts'] >= $lookbackTs) {
            $item['day'] = null;
        } else {
            continue;
        }
        $items[] = $item;
    }

    $incidents = [];
    $blips = [];
    $blipRows = [];
    foreach (history_runs_of_items($items) as $run) {
        if ($run['end']->getTimestamp() < $windowStartTs) {
            continue;
        }
        if ($run['samples'] >= HISTORY_INCIDENT_MIN_SAMPLES) {
            $incidents[] = history_incident_from_run($run);
            continue;
        }
        foreach ($run['members'] as $index) {
            $blipRows[$index] = true;
        }
        $blips[] = ['at' => history_format_utc($run['start'])];
    }

    $groups = history_day_groups($dates);
    $blipsByDay = [];
    $samples = 0;
    $online = 0;
    $lastAt = null;
    foreach ($items as $index => $item) {
        $day = $item['day'];
        if ($day === null) {
            continue;
        }
        $lastAt = $item['at'];
        if (isset($blipRows[$index])) {
            $blipsByDay[$day] = ($blipsByDay[$day] ?? 0) + 1;
            continue;
        }
        $groups[$day]['samples']++;
        $groups[$day]['pings'][] = $item['ping'];
        $samples++;
        if ($item['online']) {
            $groups[$day]['online']++;
            $online++;
        }
    }

    return [
        'days' => history_days_from_groups($groups, $blipsByDay),
        'uptime' => history_uptime_percent($online, $samples),
        'last_checked_at' => $lastAt === null ? null : history_format_utc($lastAt),
        'incidents' => array_reverse($incidents),
        'blips' => array_reverse($blips),
        'empty' => $lastAt === null,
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
