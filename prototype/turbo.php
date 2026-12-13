<?php
// Decoder for React Router single-fetch "turbo-stream" v2 (npm turbo-stream 2.4, dist/unflatten.js).

function turbo_decode(string $body): mixed
{
    $lines = array_values(array_filter(explode("\n", $body), fn ($l) => $l !== ''));
    $values = [];
    $deferred = [];
    $first = json_decode(array_shift($lines), true, 1024, JSON_THROW_ON_ERROR);
    foreach ($first as $v) { $values[] = $v; }
    foreach ($lines as $line) {
        $colon = strpos($line, ':');
        $kind = $line[0];
        $id = (int) substr($line, 1, $colon - 1);
        $parsed = json_decode(substr($line, $colon + 1), true, 1024, JSON_THROW_ON_ERROR);
        if (is_int($parsed)) {
            $deferred[$id] = [$kind, $parsed];
        } else {
            $deferred[$id] = [$kind, count($values)];
            foreach ($parsed as $v) { $values[] = $v; }
        }
    }
    $memo = [];
    $hydrate_obj = null;
    $hydrate = function (int $i) use (&$hydrate, &$hydrate_obj, &$values, &$memo, &$deferred) {
        switch ($i) {
            case -7: case -1: return null; // undefined, hole
            case -5: return null;
            case -2: return NAN;
            case -6: return INF;
            case -3: return -INF;
            case -4: return -0.0;
        }
        if (array_key_exists($i, $memo)) { return $memo[$i]; }
        $v = $values[$i];
        if (!is_array($v)) { return $memo[$i] = $v; }
        if (array_is_list($v)) {
            if (isset($v[0]) && is_string($v[0])) {
                switch ($v[0]) {
                    case 'D': return $memo[$i] = (new DateTimeImmutable('@' . intdiv((int) $v[1], 1000)))->format(DATE_ATOM);
                    case 'U': case 'B': case 'Y': return $memo[$i] = $v[1];
                    case 'R': return $memo[$i] = '/' . $v[1] . '/' . ($v[2] ?? '');
                    case 'S': return $memo[$i] = array_map($hydrate, array_slice($v, 1));
                    case 'M':
                        $m = [];
                        for ($k = 1; $k < count($v); $k += 2) { $m[(string) $hydrate($v[$k])] = $hydrate($v[$k + 1]); }
                        return $memo[$i] = $m;
                    case 'N': return $memo[$i] = $hydrate_obj($v[1]);
                    case 'P':
                        if (!isset($deferred[$v[1]])) { return $memo[$i] = ['__pending' => $v[1]]; }
                        [$kind, $at] = $deferred[$v[1]];
                        $r = $hydrate($at);
                        return $memo[$i] = $kind === 'E' ? ['__error' => $r] : $r;
                    case 'Z': return $memo[$i] = $hydrate($v[1]);
                    case 'E': return $memo[$i] = ['__error' => $v[1], 'type' => $v[2] ?? null];
                    default: return $memo[$i] = ['__plugin' => $v[0], 'args' => array_map($hydrate, array_slice($v, 1))];
                }
            }
            $memo[$i] = []; // cycle guard
            $out = [];
            foreach ($v as $n) { $out[] = $n === -1 ? null : $hydrate($n); }
            return $memo[$i] = $out;
        }
        $memo[$i] = [];
        $out = [];
        foreach ($v as $key => $n) { $out[(string) $hydrate((int) substr($key, 1))] = $hydrate($n); }
        return $memo[$i] = $out;
    };
    $hydrate_obj = function (array $o) use ($hydrate) {
        $out = [];
        foreach ($o as $key => $n) { $out[(string) $hydrate((int) substr($key, 1))] = $hydrate($n); }
        return $out;
    };
    return $hydrate(0);
}
