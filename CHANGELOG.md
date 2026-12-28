# ZenDB Changelog

> **Upgrading?** See [UPGRADING.md](UPGRADING.md) for the checks that matter, per version - tagged releases roll up every change since the previous tag. Versions bundled with CMS Builder are marked on their sections.

## [1.4.1] - 2026-12-27

> **Bundled with CMS Builder v4.2.0**

### Fixed

- **Encryption: cached column types are now cleared after a raw `ALTER TABLE`** - before, queries immediately after one on the same connection could save plain text instead of encrypted values, or vice versa

### Internal

Changes to the internal `Table` class. Nothing changes for code that only calls `DB::` methods.

- **`Table::indexes()`** - reads SHOW CREATE TABLE instead of SHOW INDEX, so some values are different:

  | Field        | Before                  | Now                                        |
  |--------------|-------------------------|--------------------------------------------|
  | `definition` | (new)                   | the index's SQL, for `ALTER TABLE ... ADD` |
  | `colsCsv`    | `title(50), date`       | `title(50), date DESC`                     |
  | `colsCsv`    | `geo(32)`               | `geo` (SPATIAL index)                      |
  | `indexType`  | `BTREE` on most servers | `HASH`, when the index says `USING HASH`   |
  | `indexType`  | `HASH`                  | `BTREE`, on a MEMORY table's default index |

- **`Table::parseIndexes($sql)`** (new) - returns the same rows from a CREATE TABLE statement or saved index lines, without a query

## [1.3.0] - 2026-12-22

> **Bundled with CMS Builder v4.1.0**

### Added

- **Check whether a table has a matching row** - `DB::hasRows('users', ['email' => $email])` returns `true` or `false`, and takes the same WHERE forms as `DB::count()`. It stops at the first match, so it's faster than `DB::count()` when many rows match. See [Checking for Rows](docs/querying-data.md#checking-for-rows---dbhasrows)

## [1.2.3] - 2026-12-18

### Changed

- **A value that won't decrypt no longer raises a warning** - a MEDIUMBLOB value that won't decrypt still comes back as raw bytes, as in 0.9.1. The "cannot decrypt" warning added in 1.2.2 also showed for values that read correctly, such as a row saved before encryption was turned on

## [1.2.2] - 2026-12-01

> **Bundled with CMS Builder v4.0.0**

The headlines: ZenDB runs 3x faster in PHP (real pages, MySQL time included, run up to 40% faster), there are complete online docs plus [ai-reference.md](docs/ai-reference.md), the whole API in one file for AI coding assistants, and `DB::withLock()` keeps two copies of a job from running at the same time. Everything else is fixes and stricter checks. This section covers every change since 0.9.1; the checks for code written against it are in [UPGRADING.md](UPGRADING.md).

### Requirements

- **SmartArray 3.0+ and SmartString 3.0+** - query results are their objects, so check their upgrade notes too (linked from [UPGRADING.md](UPGRADING.md))

### Added

- **Documentation** - guides organized by task in [docs/README.md](docs/README.md), every example verified against the current source
- **Named locks keep two copies of a job from running at the same time** - `DB::withLock()` runs a function while holding a MySQL named lock, and returns `false` without calling it when another connection holds the lock. Lock names are specific to the database and `tablePrefix`, a lock still held when the request ends is released then, and `DB::disconnect()` throws while the connection holds one. See [Named Locks](docs/named-locks.md)

  | Method                                       | Returns                                                                   |
  |----------------------------------------------|---------------------------------------------------------------------------|
  | `DB::withLock($name, $fn, $waitSeconds = 0)` | `true` when `$fn` ran, `false` when another connection holds the lock     |
  | `DB::getLock($name, $waitSeconds = 0)`       | `true` when this connection now holds the lock, `false` when another does |
  | `DB::releaseLock($name)`                     | `true` when released, `false` when this connection didn't hold it         |

- **Prefixed value placeholders** - `::?` and `:::name` (no backticks) add the table prefix inside the quoted value, for matching table names as strings: `SHOW TABLES LIKE ::?` with `user%` → `SHOW TABLES LIKE 'cms_user%'`
- **`::` works inside `{{}}`** - encrypted-column reads take the table prefix like the rest of the query: `{{::users.apiToken}}` expands to `` AES_DECRYPT(`cms_users`.`apiToken`, @ek) ``. Hardcoded prefixes still work
- **A query can start with `SELECT 1 FROM`** - the usual existence check runs as written: `DB::queryOne("SELECT 1 FROM ::users WHERE email = ?", $email)`. A `1` anywhere else still needs a placeholder; in a subquery, write `SELECT TRUE`
- **`Table` and `Server`** - internal classes for reading table facts (exists, columns, indexes, ...) and server facts (version, vendor, SSL); the old table helpers are deprecated in their favor (below)

### Performance

- **ZenDB is 3x faster than v0.9.1**, not counting MySQL's own time. Including MySQL time, real pages run up to 40% faster. What a page costs today: [docs/performance.md](docs/performance.md)

### Changed

- **SmartNull values act like `null` everywhere** - `insert()`, `update()`, and WHERE arrays treat a SmartNull (usually a missed lookup) as `null`, the same as placeholders
- **`tablePrefix` can no longer contain dots** - `connect()` throws "Invalid tablePrefix" naming the allowed characters. Rename steps in [UPGRADING.md](UPGRADING.md)
- **`connect()` throws if `NO_BACKSLASH_ESCAPES` is on** - whether it's set in `sqlMode` or, when `sqlMode` is `''`, in the server's global `sql_mode`. Remove the mode to connect
- **Record numbers as the WHERE argument work with any primary key name** - `DB::select('users', 5)` matches the table's primary key whatever its name, not only `num`. Still deprecated; use `['id' => 5]`. See [UPGRADING.md](UPGRADING.md)

### Parameter renames

Only named-argument calls are affected: an old name throws PHP's "Unknown named parameter" error. Search strings in [UPGRADING.md](UPGRADING.md).

| Method              | Old parameter  | New parameter        |
|---------------------|----------------|----------------------|
| `DB::pagingSql()`   | `$pageNum`     | `$page`              |
| `DB::decryptRows()` | `$fetchFields` | `$keysOrFetchFields` |

### Deprecated

Deprecated calls keep working and raise a notice naming their replacement and your file and line.

- **Positional values as a single array** - `"id IN (?)"` with `[1, 2, 3]` runs as `IN (1)`. Use a named placeholder: `"id IN (:ids)"` with `[':ids' => [1, 2, 3]]`
- **Extra positional values** - `DB::select('users', 'num = ?', 5, 6)` logs a deprecation notice; drop the unused values
- **Table helpers** - old names still work, IDE strikethrough only:

  | Old name (still works)       | Current name                 |
  |------------------------------|------------------------------|
  | `DB::hasTable()`             | `Table::exists()`            |
  | `DB::getTableNames()`        | `Table::names()`             |
  | `DB::getColumnDefinitions()` | `Table::columnDefinitions()` |

  One difference: `Table::columnDefinitions()` throws for unknown tables where `getColumnDefinitions()` returned `[]`

### Fixed

- **`useSmartStrings => false` works** - connections with SmartStrings disabled return raw `SmartArray` results
- **`NOT IN` with an empty list matches all rows** - `IN` with an empty list still matches none. Null values in IN lists are skipped (they never match); use `IS NULL` to match NULL rows
- **SmartString values keep their type** - a wrapped int writes `5`, and a wrapped null writes `NULL` and matches `IS NULL` in WHERE arrays (both were written as strings). See [UPGRADING.md](UPGRADING.md)
- **Floats keep exact precision** - large floats are written exactly, so equality matches can't hit the wrong rows. `NAN` and `INF` throw
- **`DB::transaction()` reports the real error** - when the connection dies mid-transaction, the catch block gets your exception, not "server has gone away"
- **`DB::disconnect()` throws inside `DB::transaction()`** - closing the connection makes MySQL roll the transaction back, so `disconnect()` throws `RuntimeException` there. Disconnect after `transaction()` returns
- **Failed queries throw when other code has turned off mysqli error reporting** - after another library in the same request called `mysqli_report(MYSQLI_REPORT_OFF)` (WordPress does when it connects), a failed query didn't throw, and `transaction()` committed the statements that had worked. It now throws `mysqli_sql_exception`, with `(mysqli_report() was turned off by other code)` added to the message
- **Ints and floats stay native after a persistent connection is replaced** - with a `p:` hostname, once the server closed an idle connection (a restart, `wait_timeout`, a KILL), that PHP worker returned int and float columns as strings until it restarted
- **`DB::count()` throws when a paging value leaves no count to return** - with a `DB::pagingSql()` value in the WHERE it returned `0` with a PHP warning from page 2 on. It now throws `InvalidArgumentException`; pass `count()` the WHERE without the paging value. See [UPGRADING.md](UPGRADING.md)
- **`versionRequired` reads real server versions** - including distro builds (`10.5.29-MariaDB-ubu2004`) and Aurora, so servers below the minimum fail to connect. See [UPGRADING.md](UPGRADING.md)
- **`DB::pagingSql()` accepts huge page numbers** - a page number from the URL can't cause a MySQL syntax error
- **LIMIT in a subquery or comment no longer throws** - in `selectOne()`, `queryOne()` and `count()`, and neither does a backtick-quoted column named `offset` or `limit`. Same for `FOR UPDATE` in `selectOne()` and `queryOne()`
- **Failed decryption warns** - a MEDIUMBLOB value that won't decrypt comes back as raw bytes with one warning per connection naming the column. An empty string comes back as `''` with no warning, as in 0.9.1
- **Invisible MEDIUMBLOB columns are encrypted** - `insert()` and `update()` encrypt `INVISIBLE` columns (MySQL 8.0.23+, MariaDB 10.3+) like any other MEDIUMBLOB
- **Encrypted columns match in any letter case** - `insert()` and `update()` encrypt `['Token' => ...]` for a `token` MEDIUMBLOB column. Booleans for an encrypted column throw
- **Encryption follows schema changes** - after DDL or `USE` through `DB::query()` on any clone, writes and reads use the new column types. After DDL through raw `DB::$mysqli`, reconnect
- **Time zones past +13:00 connect** - with `usePhpTimezone`, zones like Pacific/Kiritimati (+14:00) connect on MariaDB and MySQL before 8.0.19

### Minor

Stricter checks: invalid table names, multibyte table prefixes, hex and binary literals in query templates, placeholders inside `/* */` comments, spread named-param arrays (`...$params`), and other inputs that used to produce wrong SQL now throw with a message naming the fix (list in [UPGRADING.md](UPGRADING.md)). Also: `Table::columnDefinitions()` returns the same output on every supported server, the database password, encryption key, and encrypted-column values stay out of stack traces on PHP 8.2+, fixes for PHP builds without mysqlnd, and clearer error messages that wrap names and values in backticks instead of quotes.

- Connect sends exactly one statement on every server, `SET NAMES utf8mb4` with `time_zone` and `sql_mode` in it. A `queryLogger` sees the new text
- `DB::count()` returns `0` without a PHP warning when a `GROUP BY` or `HAVING` leaves no row
- `DB::isConnected(true)` returns `false` without a "Packets out of order" PHP warning when the server closed the connection for `wait_timeout` (PHP 8.1 to 8.3 with MySQL 8.0+)
- `connect()` no longer sets `MYSQLI_OPT_LOCAL_INFILE`. The call had no effect: `mysqli.allow_local_infile` in php.ini controls `LOAD DATA LOCAL INFILE`, as before
- The "Numeric string used as record number" error names only the array form, `['id' => $id]`. It no longer suggests an `(int)` cast, which gives 1 for a value read from a query result

## [0.9.1] - 2026-04-22

### Fixed
- SmartJoin - Prefixed keys (jointable.name, j.name) are now decrypted by default, matching the behavior of unprefixed keys
- Query methods - `$paramValues` is now reset on each query; previously, a follow-up query with fewer params than placeholders silently bound leftover values from the prior call instead of throwing
- Placeholders - `::?` / `:::name` now throw on non-string values instead of producing invalid SQL
- `DB::transaction()` - Set `$inTransaction` after `START TRANSACTION` succeeds, not before, so a failed start doesn't leave the flag stuck
- `DB::insert()` / `DB::update()` - Passing an array as a column value now throws `InvalidArgumentException`; previously, single-element arrays silently stored only the first value and multi-element arrays triggered MySQL error 1064
- `DB::queryOne()` / `DB::selectOne()` - Now rejects `FOR UPDATE`, `FOR SHARE`, and `LOCK IN SHARE MODE` to prevent the appended `LIMIT 1` from breaking MySQL syntax
- `DB::queryOne()` / `DB::selectOne()` - Now rejects trailing `--` / `#` and `;` that would break the auto-appended `LIMIT 1`
- `DB::rawSql()` - Now returns `'NULL'` when it receives `null` (previously returned an empty string)
- `DB::escapef()` - Placeholder / value count mismatch now throws; previously, missing values silently became NULL and extras were dropped
- `DB::$mysqli->lastQuery` - No longer overwritten by the internal encryption probe during DB::insert() / DB::update()

### Changed
- Encryption - `encryptionKey` now automatically encrypts/decrypts all MEDIUMBLOB fields if set.  Mixed usage (some encrypted, some not) no longer supported
- Require `itools/smartarray` `^2.6.6`

### Removed
- `DB::like()` - Use `DB::likeContains()`, `DB::likeStartsWith()`, or `DB::likeEndsWith()` instead

---

## [0.9.0] - 2026-03-31
> Initial public release

First public release on Packagist. ZenDB is a PHP/MySQL database layer that's easy to use and hard to misuse.

### Highlights
- **SQL injection is impossible** - Queries with inline values are rejected. Every dynamic value goes through placeholders, not because you remembered, but because there's no other way. Named (`:name`) and positional (`?`) placeholders, plus backtick variants for identifiers
- **XSS is prevented by default** - Results come back as SmartArrays of SmartStrings that HTML-encode themselves on output. You don't call `htmlspecialchars()`, and neither does the next developer
- **Fast to learn** - Methods mirror SQL: `select`, `insert`, `update`, `delete`. If you know MySQL, you already know ZenDB
- **Smart joins** - Table-prefixed keys let you walk join results as `$row->users->name`
- **Transactions** - `DB::transaction()` with automatic commit, rollback, and nesting prevention
- **Automatic column encryption** - Configure `encryptionKey` and `MEDIUMBLOB` columns are transparently encrypted on write and decrypted on read
- **Query helpers** - `DB::rawSql()`, `DB::pagingSql()`, `DB::likeContains()`, `DB::encryptValue()`, and friends
