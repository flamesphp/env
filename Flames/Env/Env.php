<?php
declare(strict_types=1);


namespace Flames\Env;

use Flames\Collection\Arr;

class Env
{
    public static function get($key): mixed
    {
        $key = (string)$key;
        if ($key === '') {
            return null;
        }

        if (defined('MODULE') && MODULE === 'CLIENT') {
            $public = \Flames\Ready\ResetData::$data['.env.public'] ?? [];
            if (!isset($public[$key])) {
                return null;
            }
        }

        $store = \Flames\Ready\ResetData::$data['.env'] ?? null;
        if ($store !== null && isset($store[$key])) {
            return $store[$key];
        }

        return null;
    }

    public static function set(mixed $key, mixed $value): void
    {
        $key = (string)$key;
        if ($key === '' || !isset(\Flames\Ready\ResetData::$data['.env'])) {
            return;
        }

        \Flames\Ready\ResetData::$data['.env'][$key] = $value;
    }

    public static function getAll(): Arr
    {
        return Arr(\Flames\Ready\ResetData::$data['.env'] ?? []);
    }

    public static function save(): void
    {
        $path = ROOT_PATH . '.env';
        $raw  = str_replace(["\r\n", "\r"], "\n", file_get_contents($path));

        $store       = Arr(\Flames\Ready\ResetData::$data['.env'] ?? []) ?? Arr();
        $keys        = $store->getKeys()->toArray();
        $rewriteKeys = [];
        $mount       = '';

        foreach (explode("\n", $raw) as $line) {
            if (str_starts_with($line, "\n") || str_starts_with($line, '#') || str_contains($line, '=') === false) {
                $mount .= ($line . "\n");
                continue;
            }

            $var = trim(explode('=', $line)[0]);

            if (in_array($var, $keys, true)) {
                $rewriteKeys[] = $var;
            }

            $mount .= ($var . '=' . self::formatValue($store[$var] ?? null) . "\n");
        }

        foreach (array_diff($keys, $rewriteKeys) as $key) {
            $mount .= ($key . '=' . self::formatValue($store[$key]) . "\n");
        }

        @file_put_contents($path, $mount);
    }

    public static function reload(): void
    {
        $path = ROOT_PATH . '.env';

        if (!file_exists($path)) {
            \Flames\Ready\ResetData::$data['.env']        = [];
            \Flames\Ready\ResetData::$data['.env.public'] = [];
            return;
        }

        $parser = new Parser();
        if (!$parser->parseFile($path)) {
            $count  = count($parser->errors());
            $errors = implode(' ', $parser->errors());
            throw new \UnexpectedValueException("{$count} error(s) where detected while parsing dotenv. {$errors}");
        }

        \Flames\Ready\ResetData::$data['.env']        = $parser->get();
        \Flames\Ready\ResetData::$data['.env.public'] = array_fill_keys($parser->getPublicKeys(), true);
    }

    protected static function formatValue(mixed $value): string
    {
        if ($value === true)  return 'true';
        if ($value === false) return 'false';
        $value = (string)$value;
        return str_contains($value, ' ') ? '"' . $value . '"' : $value;
    }
}
