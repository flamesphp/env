# Flames Env — AI Developer Instructions

This document describes every class and method in the `flamesphp/env` package. Use it as context when working with AI-assisted coding (vibecode) inside a Flames PHP project.

## Package Overview

`flamesphp/env` is the **environment configuration layer** for the Flames PHP framework. It reads the project `.env` file, parses it into typed PHP values, and exposes a simple static API for reading and writing configuration at runtime.

Everything in Flames that depends on configuration — including the global **`dump()`** helper — ultimately reads from the in-memory store populated by this package.

**Requirements:** PHP `^8.3`, strict types enabled everywhere.

**External constants expected at runtime:**

| Constant    | Purpose |
|------------|---------|
| `ROOT_PATH` | Absolute path to the project root (trailing slash). Used to resolve `{ROOT_PATH}.env`. |

**External dependencies referenced (not bundled in this repo):**

| Dependency | Role |
|-----------|------|
| `Flames\Ready\ResetData` | Holds the parsed `.env` array at `ResetData::$data['.env']`. Reset between requests in worker mode. |
| `Flames\Collection\Arr` | Collection wrapper returned by `Env::getAll()` and used internally in `Env::save()`. |
| Global `Arr()` helper | Factory function from `flamesphp/autoload` that wraps arrays in `Flames\Collection\Arr`. |

---

## How This Package Connects to `dump()`

The global `dump()` function is **not defined in this repo**. It lives in `flamesphp/autoload/resources/functions.php` and is loaded by `Flames\Framework\Boot::registerDumpper()`.

However, **`dump()` behavior is entirely controlled by env keys parsed by this package**:

```php
// flamesphp/autoload/resources/functions.php
if (Env::get('DUMP_ENABLED')) {
    // Rich HTML output via Flames\Dumpper\Dump (PhpStorm links, expandable trees, etc.)
    function dump(): void { /* ... */ }
} else {
    // Fallback to native PHP var_dump()
    function dump(): void { var_dump(func_get_args()); }
}
```

`Flames\Dumpper\Dump::dump()` also reads `Env::get('ENVIRONMENT')` to decide whether to surface internal dump errors in development.

### Bootstrap order (critical for AI agents)

```
Kernel::setup()
  ├── define ROOT_PATH, FLAMES_PATH, APP_PATH
  ├── Autoload::run()
  └── Env::reload()          ← .env parsed into ResetData::$data['.env']

Boot::register()
  ├── registerDate()         ← reads Env::get('DATE_TIMEZONE')
  ├── registerDumpper()      ← loads functions.php; dump() branch chosen by DUMP_ENABLED
  ├── registerErrorHandler() ← reads Env::get('ERROR_HANDLER_ENABLED')
  └── registerRoute()
```

**Rule:** `Env::reload()` always runs **before** `dump()` is defined. Changing `DUMP_ENABLED` at runtime via `Env::set()` does **not** redefine the global `dump()` function — that decision is made once at bootstrap. To change dump behavior, update `.env` and reload the process (or worker).

### Env keys most relevant to `dump()`

| Key | Typical value | Effect |
|-----|---------------|--------|
| `DUMP_ENABLED` | `true` / `false` | Selects rich Dumpper output vs native `var_dump()` when `functions.php` loads. |
| `ENVIRONMENT` | `development` / `production` | When `development`, `Flames\Dumpper\Dump` echoes parse/render errors; otherwise failures are silent (returns `5463`). |

Example `.env` entries:

```dotenv
ENVIRONMENT=development
DUMP_ENABLED=true
```

---

## File Map

```
Flames/Env/
├── Env.php      # Public API: get, set, getAll, save, reload
└── Parser.php   # @internal Dotenv parser (string/file → typed array)
```

---

## In-Memory Store

Parsed env data lives in:

```php
\Flames\Ready\ResetData::$data['.env']  // array<string, mixed>
```

| Operation | Store effect |
|-----------|--------------|
| `Env::reload()` | Replaces the entire store from `{ROOT_PATH}.env`. |
| `Env::set($key, $value)` | Updates a single key in the store (no file write). |
| `Env::save()` | Writes store values back to `{ROOT_PATH}.env`. |
| `ResetData::clean()` | Resets `$data` to the frozen snapshot (used between requests in Ready worker mode). |

Values are **typed** after parsing: `true`, `false`, `null`, `int`, `float`, or `string` — not always strings.

---

## `Flames\Env\Env`

Public static API for environment access. All methods are static; there is no instance state.

### `public static function get($key): mixed`

Reads a single env value from the in-memory store.

**Parameters:**

- `$key` — env variable name (cast to string).

**Returns:**

- The parsed value (`string`, `int`, `float`, `bool`, or `null`) if the key exists in the store.
- `null` if the key is empty, missing, or the store has not been initialized.

**Does not** fall back to `getenv()` or `$_ENV`. Only reads `ResetData::$data['.env']`.

```php
$dbHost = Env::get('DATABASE_DEFAULT_HOST');
$dumpOn = Env::get('DUMP_ENABLED'); // bool|null after parsing
```

---

### `public static function set(mixed $key, mixed $value): void`

Updates a value in the in-memory store at runtime.

**Parameters:**

- `$key` — env variable name (cast to string).
- `$value` — any PHP value to store.

**Behavior:**

- No-op if `$key` is empty.
- No-op if `ResetData::$data['.env']` is not set (env never bootstrapped).
- Does **not** write to the `.env` file. Call `Env::save()` to persist.

```php
Env::set('DATABASE_DEFAULT', 'testing');
Env::save(); // optional persistence
```

Used by framework internals (e.g. `Flames\Orm\Database`) to override config without editing the file.

---

### `public static function getAll(): Arr`

Returns all env entries wrapped in a `Flames\Collection\Arr`.

**Returns:** `Arr` built from `ResetData::$data['.env']` (empty `Arr` if unset).

**Use case:** Error pages and debug tooling that need the full env snapshot (e.g. `Flames\Errors\Handler\PrettyPageHandler` masks and displays env vars).

```php
$all = Env::getAll();
$keys = $all->getKeys();
```

---

### `public static function save(): void`

Persists the in-memory store back to `{ROOT_PATH}.env`.

**How it works:**

1. Reads the current `.env` file from disk.
2. Normalizes line endings to `\n`.
3. Walks each line of the original file:
   - **Comments, blank lines, and lines without `=`** — preserved verbatim.
   - **Lines with `KEY=...`** — if `KEY` exists in the store, the line is rewritten as `KEY=<formatted value>`.
4. Keys present in the store but **not** found in the original file are **appended** at the end.
5. Writes the result with `@file_put_contents()`.

**Value formatting** (via `formatValue()`):

| PHP value | Written as |
|-----------|------------|
| `true` | `true` |
| `false` | `false` |
| string with spaces | `"value with spaces"` |
| other strings | unquoted |

**Important:** Only keys in the in-memory store are rewritten or appended. Keys in the file that are **not** in the store keep their original line text during the walk (the line is still emitted, but value comes from `$store[$var] ?? null` which may produce `KEY=`).

---

### `public static function reload(): void`

Reloads env from disk into the in-memory store.

**Behavior:**

- Path: `ROOT_PATH . '.env'`.
- If the file **does not exist**: sets `ResetData::$data['.env'] = []` and returns.
- If the file **exists**: parses it via `Parser::fromPath($path)` and replaces the store.

**Called automatically** at bootstrap by `Flames\Kernel::setup()` and `Flames\Ready\Kernel\Boot::onWorkerBoot()`.

```php
Env::reload(); // re-read .env after external file change
```

Parse failures throw `\UnexpectedValueException` (from `Parser::fromPath`).

---

### `protected static function formatValue(mixed $value): string`

`@internal` — used by `save()` to serialize PHP values back to dotenv syntax.

See the formatting table under `save()` above.

---

## `Flames\Env\Parser`

`@internal` — Dotenv file parser. Converts `.env` text into a typed associative array. Not intended for direct use in application code; prefer `Env::reload()` and `Env::get()`.

### Instance properties

| Property | Type | Purpose |
|----------|------|---------|
| `$content` | `array` | Parsed key → typed value pairs. |
| `$errors` | `array` | Human-readable error messages per invalid line. |
| `$line` | `int` | Current line number during parsing. |

---

### `public function parseString($string): bool`

Parses a dotenv string from scratch.

**Steps:**

1. Resets `$line`, `$content`, and `$errors`.
2. Splits on `\n` after normalizing `\r\n`, `\n\r`, and `\r`.
3. Trims each line and calls `parseLine()`.
4. Runs `expandVariables()` to resolve `${VAR}` references.
5. Returns `true` if `$errors` is empty, `false` otherwise.

Does **not** throw; check return value or call `errors()`.

---

### `public function parseFile($path): bool`

Reads a file with `file_get_contents($path)` and delegates to `parseString()`.

Returns the same boolean success flag as `parseString()`.

---

### `public function get(): array`

Returns the parsed `$content` array (key → typed value).

Call after a successful `parseString()` / `parseFile()`.

---

### `public function errors(): array`

Returns the `$errors` array collected during parsing.

Each entry is a string like `"Line #3: missing closing quote."`.

---

### `public static function fromPath($path, array $defaults = []): array`

**Primary entry point** used by `Env::reload()`. Parses a file and returns the final array, or throws on failure.

**Parameters:**

- `$path` — absolute path to the `.env` file.
- `$defaults` — optional fallback values merged after parsing.

**Behavior:**

1. Reads file content with `@file_get_contents($path)` (empty string if unreadable).
2. Creates a new `Parser` and calls `parseString()`.
3. On failure: throws `\UnexpectedValueException` with error count and messages.
4. Merges `$defaults`: for each default key, applies the default when the key is missing **or** when the parsed value is empty (`empty()`) and the default is not `false`.
5. Returns the final content array.

```php
// Internal usage only — Env::reload() wraps this
$data = Parser::fromPath(ROOT_PATH . '.env');
```

---

### `protected function parseLine($line): void`

Parses a single trimmed line.

**Skipped lines:**

- Empty lines.
- Comment lines starting with `#`.

**Validation:**

- Must match `KEY=VALUE` (exactly one `=` split).
- Key must match `/^[A-Z][A-Z0-9_]*$/i` (alphanumeric + underscore; cannot start with a digit).

**Value routing:**

- Starts with `'` or `"` → `parseQuotedValue()`.
- Otherwise → strip inline `#` comment, then `parseUnquotedValue()`.

Errors are appended to `$errors` and the line is skipped on failure.

---

### `protected function parseUnquotedValue($value): mixed`

Parses an unquoted dotenv value.

| Input | Result |
|-------|--------|
| empty, `#...`, or `null` (case-insensitive) | `null` |
| contains whitespace | error; `null` |
| `true` (case-insensitive) | `true` (bool) |
| `false` (case-insensitive) | `false` (bool) |
| numeric without `.` | `int` |
| numeric with `.` | `float` |
| anything else | `string` |

---

### `protected function parseQuotedValue($value): string`

Parses single- or double-quoted strings.

**Rules:**

- Opening quote must be closed on the same line.
- Only `#` comments may follow the closing quote; anything else is an error.
- Escape sequences inside quotes: `\n`, `\"`, `\'`, `\t`.

**Returns:** the unescaped string content, or `null` on error (with message in `$errors`).

```dotenv
MESSAGE="Hello\nWorld"
API_KEY='single-quoted'
```

---

### `protected function expandVariables(): void`

Post-processing pass that resolves variable interpolation in string values.

Runs in a loop until no more expansions occur (supports chained references).

---

### `protected function expandLineVariables($key, mixed $value): bool`

Expands `${VAR}` placeholders in a single entry.

**Returns `false` (no change) when:**

- Value is `null`.
- Value is not a `string` (booleans, ints, floats are never expanded).

**Expansion modes:**

1. **Whole value is a single reference** — `${OTHER}`:
   - Replaces the entire value with `$this->content['OTHER']`, or `null` if undefined.

2. **Embedded references** — `"prefix_${HOST}_suffix"`:
   - Each `${VAR}` is replaced with `(string) $this->content['VAR']`, or `''` if undefined.
   - Non-string referenced values are cast to string.

Returns `true` when any replacement was made.

```dotenv
HOST=localhost
URL=http://${HOST}:8080
# URL becomes "http://localhost:8080"
```

---

## Supported `.env` Syntax Summary

```dotenv
# Comments and blank lines are preserved by Env::save()

APP_NAME=MyApp
DEBUG=true
PORT=8080
TIMEOUT=3.14
OPTIONAL=
EMPTY=null

QUOTED="value with spaces"
SINGLE='also works'

# Variable interpolation (string values only)
BASE=/api
ENDPOINT=${BASE}/v1

# Inline comments (unquoted values only)
KEY=value  # this is a comment
```

**Invalid examples** (parser records errors):

```dotenv
123BAD=startswithdigit   # invalid key
NO_EQUALS_SIGN           # missing =
UNQUOTED SPACES=bad      # spaces require quotes
"BROKEN=missing quote
TRAILING=bad" extra       # content after closing quote
```

---

## Data Flow Diagram

```
{ROOT_PATH}.env
       │
       ▼
  Env::reload()
       │
       ▼
  Parser::fromPath()
       │
       ├── parseString() ──► parseLine() per line
       │                         │
       │                         ├── quoted → parseQuotedValue()
       │                         └── unquoted → parseUnquotedValue()
       │
       ├── expandVariables() ──► ${VAR} substitution
       │
       └── merge $defaults (if any)
       │
       ▼
ResetData::$data['.env']   ← typed in-memory store
       │
       ├── Env::get('KEY')           ← app & framework config
       ├── Env::set('KEY', value)    ← runtime override
       ├── Env::getAll()             ← debug / error pages
       │
       └── Boot::registerDumpper()
                 │
                 ▼
           dump() defined using Env::get('DUMP_ENABLED')
                 │
                 ▼
           Flames\Dumpper\Dump (when enabled)
                 │
                 └── reads Env::get('ENVIRONMENT') on errors
```

---

## Conventions for AI-Assisted Development

1. **Always read config via `Env::get()`**, not `getenv()` or raw `.env` parsing. The store holds typed values.

2. **Bootstrap before use:** Ensure `Env::reload()` has run (normally automatic via `Kernel::setup()`). If you read env before bootstrap, you get `null`.

3. **`dump()` is env-driven:** Set `DUMP_ENABLED=true` in `.env` for rich debugging. The global function is registered once; toggling at runtime with `Env::set()` alone won't switch implementations.

4. **Runtime overrides:** Use `Env::set()` for temporary changes (tests, dynamic DB switching). Call `Env::save()` only when the `.env` file should be permanently updated.

5. **Parser is internal:** Do not instantiate `Parser` in application code. Use `Env::reload()` and handle `\UnexpectedValueException` at the framework level.

6. **Strict types:** All files use `declare(strict_types=1)`. Match this in any code you add.

7. **Key naming:** Follow `SCREAMING_SNAKE_CASE`. Keys must start with a letter (not a digit).

8. **Boolean env checks:** Because values are typed, prefer strict comparison:

   ```php
   if (Env::get('DUMP_ENABLED') === true) { /* ... */ }
   if (Env::get('ERROR_HANDLER_ENABLED') !== true) { return; }
   ```

9. **Do not commit secrets:** This package reads/writes `.env` at `ROOT_PATH`. Never commit real credentials; use `.env.example` for templates.

10. **Cross-package context:** For autoload, async helpers, and the full `dump()` implementation details, see `vendor/flamesphp/autoload/INTRUCTIONS.md`.
