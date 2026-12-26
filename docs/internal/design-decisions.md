# ZenDB Design Decisions

Settled decisions with their rationale. Check here before proposing a feature,
a rename, or a refactor: if it has a heading below, it was already debated.
Decisions can be reopened, but reopen them against the reasons recorded here,
not from scratch.

This file keeps only the options we rejected and why; current behavior is
documented in signatures, docblocks, the changelog, and tests.

---

Contents:

- [Design Philosophy](#design-philosophy)
- [DB::upsert() - DECIDED: Not adding (2026-03)](#dbupsert---decided-not-adding-2026-03)
- [DB::hasRows() - DECIDED: Added, and not as exists() (2026-12)](#dbhasrows---decided-added-and-not-as-exists-2026-12)
- [Naming: queryLogger - DECIDED: Keep (2026-03)](#naming-querylogger---decided-keep-2026-03)
- [DB::clone() - DECIDED: Keep (2026-03)](#dbclone---decided-keep-2026-03)
- [Config Storage - DECIDED: Keep typed properties + credential vault (2026-03)](#config-storage---decided-keep-typed-properties--credential-vault-2026-03)
- [Naming: rawHtml() - DECIDED: Only name for unencoded output (2026-07)](#naming-rawhtml---decided-only-name-for-unencoded-output-2026-07)
- [Positional Parameters - DECIDED: Allowlist, max 3 direct (2026-07)](#positional-parameters---decided-allowlist-max-3-direct-2026-07)
- [Smart Join Alias Keys - DECIDED: Self-joins only (2026-07)](#smart-join-alias-keys---decided-self-joins-only-2026-07)
- [Encrypted-Column Qualifiers - DECIDED: `::` works inside `{{}}` (2026-07)](#encrypted-column-qualifiers---decided--works-inside--2026-07)
- [Dotted Table Prefixes - DECIDED: Banned (2026-08)](#dotted-table-prefixes---decided-banned-2026-08)
- [HTML Composition - DECIDED: SmartString's appendHtml()/wrapHtml() are the answer (2026-08)](#html-composition---decided-smartstrings-appendhtmlwraphtml-are-the-answer-2026-08)
- [Undocumented on Purpose - DECIDED (2026-07)](#undocumented-on-purpose---decided-2026-07)
- [Deprecation Notices - DECIDED: The `@` on `trigger_error()` stays (2026-08)](#deprecation-notices---decided-the--on-trigger_error-stays-2026-08)
- [Replay Mode - DECIDED: Benchmarking only (2026-08)](#replay-mode---decided-benchmarking-only-2026-08)
- [Empty-Quotes Gap - DECIDED: Keep allowing `''` (2026-08)](#empty-quotes-gap---decided-keep-allowing--2026-08)
- [setlocale(): Turkish and Azeri Locales - DECIDED: Not supported (2026-10)](#setlocale-turkish-and-azeri-locales---decided-not-supported-2026-10)
- [CALL Through query() - DECIDED: Won't fix (2026-11)](#call-through-query---decided-wont-fix-2026-11)
- [Named Locks - DECIDED: withLock(), getLock(), releaseLock() (2026-11)](#named-locks---decided-withlock-getlock-releaselock-2026-11)
- [Table Return Values - DECIDED: Columns keyed by name, indexes and foreign keys as lists (2026-11)](#table-return-values---decided-columns-keyed-by-name-indexes-and-foreign-keys-as-lists-2026-11)
- [Table::indexes() - DECIDED: Reads SHOW CREATE TABLE, not SHOW INDEX (2026-12)](#tableindexes---decided-reads-show-create-table-not-show-index-2026-12)
- [SELECT 1 FROM - DECIDED: Allowed at the start of a template only (2026-11)](#select-1-from---decided-allowed-at-the-start-of-a-template-only-2026-11)
- [Failed Decryption - DECIDED: Raw bytes, no warning (2026-12)](#failed-decryption---decided-raw-bytes-no-warning-2026-12)
- [Other Ideas Rejected (2026-03)](#other-ideas-rejected-2026-03)

## Design Philosophy

- **Convention over configuration** - sensible defaults, minimal setup
- **Safety by default** - injection-proof templates (`assertSafeTemplate` rejects quotes/numbers),
  XSS-safe output via SmartString, credential vault prevents serialization leaks
- **Minimal ceremony** - one method call does the right thing
- **Transparent complexity hiding** - auto-encryption for MEDIUMBLOB columns is the best example:
  the developer doesn't need to know anything about AES or key derivation
- **Thin layer over MySQL** - developers write SQL when they need SQL, the library handles
  escaping, prefixing, and result wrapping
- **Not an ORM** - no query builders, no relationship mapping, no fluent chaining.
  Query builders were rejected unanimously; raw SQL with safe placeholders is
  the abstraction level ZenDB wants.

---

## DB::upsert() - DECIDED: Not adding (2026-03)

Would wrap MySQL's `INSERT ... ON DUPLICATE KEY UPDATE`.

1. **Requires a unique index to work.** A developer who can set up a composite
   unique index can write the SQL.
2. **Not a repetitive pattern.** You write it once per table, not fifty times a
   day.
3. **Already a one-liner with existing tools:**
   ```php
   DB::query("INSERT INTO ::settings SET `user_id` = ?, `key` = ?, `value` = ?
              ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", $userId, $key, $val);
   ```
4. **More variants would follow:** `insertIgnore()`, `replace()`, and other
   MySQL-specific ones.
5. **Doesn't match the transparency philosophy.** Auto-encryption works because the
   developer doesn't need to understand AES. Upsert still requires understanding
   unique indexes and conflict semantics; it only shortens the syntax.

Also ruled out as a docs recipe (2026-07): CMS Builder has no easy way to
create a multi-column unique index, so the main audience can't meet the
precondition. The one-liner above stays here, not in common-patterns.

---

## DB::hasRows() - DECIDED: Added, and not as exists() (2026-12)

A yes/no check used to be `DB::count()` in an `if`, or
`DB::queryOne("SELECT 1 FROM ...")->isNotEmpty()`. CMS Builder had 37 of them:
23 counted every match to test for zero, and 14 used the longer form.

It runs `SELECT EXISTS(SELECT 1 FROM ...)`. Times in ms on MySQL 8.3.0 with
131,072 rows; MariaDB 11.3.2 showed the same pattern:

| Check                             | `COUNT(*)` | `SELECT 1 ... LIMIT 1` | `EXISTS` |
|-----------------------------------|------------|------------------------|----------|
| No WHERE                          | 4.1        | 0.17                   | 0.16     |
| Every row matches, no index       | 30.7       | 0.19                   | 0.18     |
| No row matches, no index          | 24.8       | 24.4                   | 25.1     |
| One row matches, indexed          | 0.18       | 0.18                   | 0.19     |
| `ORDER BY` on an unindexed column | 114        | 332                    | 0.2      |

Rejected:

- **`exists()`** - the most common name in other libraries, but
  `if (!DB::exists('accounts'))` reads as "there's no such table", and
  `Table::exists('accounts')` is exactly that check. `DB::exists()` throws and
  names both methods.
- **An option on `count()`** - `count()` ends in `...$params`, so there's no
  place for one.
- **An opposite, such as `isEmpty()`** - `!DB::hasRows('users')` says it.
- **Rejecting `LIMIT` and `OFFSET`, as `count()` does** - both work inside
  `EXISTS`, and `OFFSET` answers "are there more than N?".

---

## Naming: queryLogger - DECIDED: Keep (2026-03)

Considered `queryHandler`, `onQuery`, `queryListener`, `queryHook`, and callback-
suffixed variants. Kept `queryLogger` because the suffix difference from
`loadHandler` is deliberate: `loadHandler` controls behavior (returns data),
`queryLogger` observes (fire-and-forget). Matching the names would invite
returning something from the logger expecting to influence the query.

---

## DB::clone() - DECIDED: Keep (2026-03)

Not about wanting a second connection: it's the **same connection** with
different settings. Primary use case is turning off SmartStrings or SmartJoins
for specific queries:

```php
$raw = DB::clone(['useSmartStrings' => false]);
$rows = $raw->select('users', ['status' => 'active']);
// Same MySQL connection, plain strings instead of SmartString objects
```

Shares the mysqli connection; only the settings diverge. Calling `DB::connect()`
again throws (already connected), and `new Connection()` opens a whole new
MySQL connection, which is not the same thing.

---

## Config Storage - DECIDED: Keep typed properties + credential vault (2026-03)

A proposal to replace the typed config properties and WeakMap credential vault
with a single `config()` get/set method was rejected: it trades type safety,
IDE support, and static analysis for uniformity, and breaks PHP's automatic
property copying on clone. Config stays as typed properties.

One cleanup worth doing if this code is ever touched: add a `SENSITIVE_KEYS`
constant so `__debugInfo` masking can't silently miss a newly added sensitive
key.

---

## Naming: rawHtml() - DECIDED: Only name for unencoded output (2026-07)

`rawHtml()` is the single callable name for skipping HTML-encoding; no aliases.
"Trusted"/"safe" names claim something the method can't verify (the
mark_safe/html_safe failure mode: the name promises safety the caller may not
have established). "Raw" names the actual behavior and matches `DB::rawSql()`.
One name keeps an XSS audit to a single grep token. SmartString's error hints
catch attempts to call `unsafe()`, `unescaped()`, `trusted()`, `trustedHtml()`,
`unsafeHtml()`, `raw()`, and `html()` and suggest `rawHtml()`.

---

## Positional Parameters - DECIDED: Allowlist, max 3 direct (2026-07)

Params are valid as (1) up to 3 direct non-array values for `?` placeholders,
or (2) one array of `':name' => value` pairs. Positional values passed in a
single array raise `E_USER_DEPRECATED`; the max-3 error text points to named
placeholders. Unused NAMED params stay allowed so param arrays can be shared
across queries; known accepted cost: a named value whose SQL half was
forgotten goes unwarned.

---

## Smart Join Alias Keys - DECIDED: Self-joins only (2026-07)

Row keys for aliased tables use the base table name (`get('accounts.name')`),
not the alias (`get('a.name')`); alias keys exist only in self-joins, where
they're the only way to disambiguate. Rationale: base-table keys force more
readable template code. Memory cost was measured and ruled out as a factor
(extra keys share value zvals via copy-on-write, ~36 bytes/row per key); the
deciding factors were template readability and `print_r()` noise (a 3-table
`SELECT *` join already yields ~79 keys).

---

## Encrypted-Column Qualifiers - DECIDED: `::` works inside `{{}}` (2026-07)

`{{...}}` contents are SQL, not a method argument: write the column reference
exactly as you would without encryption, then wrap it in braces. `::` applies
`tablePrefix` inside the braces just as it does outside (`{{::users.apiToken}}`
matches `FROM ::users`); alias and already-prefixed qualifiers stay as written
(`{{u.apiToken}}`).

Auto-prefixing the table half (matching how `select('users')` takes base
names) was rejected: the expansion can't tell an alias from a table name, so
`FROM ::users u ... {{u.apiToken}}` would become `cms_u.apiToken` and break
the common join form. Guessing from the schema is the schema-awareness magic
rejected under Other Ideas Rejected. Method arguments take base names because
the whole argument is a table name by definition; inside SQL text, `::` is
the marker, and `{{}}` is part of SQL text.

---

## Dotted Table Prefixes - DECIDED: Banned (2026-08)

CMS Builder's installer used to accept prefixes like `client2.cms_`, naming
tables literally (`client2.cms_news`, dot included - CMS Builder quotes full
names in one backtick pair, so that's the only reading that ever worked
there). Full literal-dot support was built and working (validation, `::`
emitting backticked names, `{{::table.column}}`, the test suite on a dotted
default prefix), then reverted after researching what the rest of the world
does:

- WordPress had this exact issue in 2004 (Trac #910) and hard-bans dots:
  "$table_prefix can only contain numbers, letters, and underscores".
- Drupal supports dotted prefixes with the OPPOSITE meaning: `'shared.'` is
  a `database.` qualifier for cross-database table sharing, and identifier
  quoting for MySQL 8 broke it (#3186120) - the same collision from the
  other side.
- Laravel, Doctrine, and CodeIgniter all read a dot in a name as a
  qualifier. No mainstream library treats it as a literal prefix character.

So a dot in a prefix is ambiguous - a user writing `'shared.'`
more likely means cross-database than literal-dot tables - and ZenDB refuses
at config time instead of guessing. Existing dotted installs migrate with
RENAME TABLE (steps in UPGRADING.md), reviewed as part of the CMS Builder
upgrade notes.

Kept from the exploration (correct regardless of dots):

- Base names are validated before the prefix is added; `columns()`,
  `hasColumn()`/`columnNames()`, and the FOREIGN KEY methods fail fast on
  invalid names like the other schema helpers.
- `exists()` and `existsFull()` throw for invalid names, dots included,
  same as every other method that takes a table name. A dot carve-out for
  existsFull() was considered and dropped: it was really motivated by our
  own dotted-prefix support, existsFull() already answered false for other
  legal MySQL names like `my table`, and both probes only ever see the
  current database (clone() can't switch databases; a clone shares the
  mysqli connection, so `USE` would switch the original too). Checking a
  name ZenDB couldn't have created is an information_schema one-liner,
  shown in the existsFull() docblock. The deprecated hasTable() and
  tableExists() shims keep answering false for invalid names.
- `decryptExpr()` takes one dot at most (column or table.column); a second
  dot would build a database-qualified reference no caller means.

---

## HTML Composition - DECIDED: SmartString's appendHtml()/wrapHtml() are the answer (2026-08)

The question started here: templates wrapping a query-result field in markup
only when the field has a value. The ruling is in SmartString's design decisions:
SmartString's `appendHtml()`/`wrapHtml()` cover the idiom (missing value
returns "", so no wrapper markup is output), and result fields are
SmartStrings so they get both directly - ZenDB adds nothing. Rejected across
the family: a SmartHtml type, encode-on-append, entity-sniffing, and further
`*Html()` name variants. If richer safe-HTML composition is ever needed, the
design is a dedicated safe-HTML type (details in SmartString's
design-decisions entry).

---

## Undocumented on Purpose - DECIDED (2026-07)

The docs deliberately omit these; the omission is a decision, not a gap.

Two docblock tags mark a method or property the docs leave out (2026-11):

- **`@internal`** - only ZenDB calls it.
- **`@undocumented`** - used by our own code, left out of the docs, and can change
  in any release. CMS Builder and our tools call these, and we update the callers
  in the same change.

`@internal` makes PhpStorm flag every call from outside ZenDB, so anything CMS
Builder calls is `@undocumented`. `DocsCoverageTest` skips methods with either
tag, as it skips `@deprecated`.

- **`Server`, `Table`/`TableInfo`** - internal, may change; class headers say so.
  `DB::$server` is `@undocumented`: CMS Builder reads the server version from it.
- **`DB::isIdentifier()`, `DB::assertIdentifier()`** - `@undocumented`; the
  safe-identifier check every table and column name passes through, kept callable
  for code that builds SQL outside templates (alongside `escape()`/`escapef()`),
  where backtick placeholders aren't available.
- **`queryLogger`, `loadHandler` config keys** - `@undocumented`; CMS Builder
  sets both at connect. The PII note (logged SQL contains inlined user values) is
  in the queryLogger docblocks.
- **`escapeCSV()`, `whereSql()`** - `@undocumented`, exist so ZenDB and
  CMS Builder can build their own SQL; placeholders and WHERE arrays are the
  supported API.
- **`escape()`, `escapef()`** - `@undocumented`. CMS Builder's field editor shows
  `escape()` to site developers for list options queries, which are saved as text
  templates and can't take a placeholder, and CMS Builder code calls `escapef()`
  for SQL built in pieces. They stay out of every doc, `ai-reference.md` included:
  the docs teach placeholders, and listing two ways to escape by hand next to them
  would invite SQL built by joining strings. The docblocks are the documentation
  for anyone who already knows to look: each says to use a placeholder wherever
  one can go, `escape()`'s says the result is only safe between quotes, and
  `escapef()`'s lists what each value type becomes.
- **`castBinary()`** - `@undocumented` (2026-11). Writes
  `CAST('value' AS BINARY)`, so after `=` only the identical string matches, for
  lookups by a generated value (a token, code or id);
  [exact-match-matrix.md](exact-match-matrix.md) has what it matched and cost
  after `=` and in IN on every supported server. The name says what the method
  does, as `rawSql()` and `decryptExpr()` do: it doesn't write the `=`, and the
  cast also works after `!=`, `<` and `LIKE`, which the report didn't test.
  Names for the main use lost: `exactMatch()` because most readers already call
  a plain `=` an exact match and the cast isn't exact on an integer column,
  `binaryEquals()` and `binaryMatch()` because they describe one operator.
  "Sql" stays out of the name because the method escapes its input, as the
  `like*()` helpers do and `rawSql()` doesn't. null and SmartNull become NULL,
  which matches no rows; floats and arrays aren't accepted.
- **RawSql as the WHERE argument** - `select()`, `selectOne()`, `update()`,
  `delete()`, and `count()` accept a `RawSql` object as `$whereEtc` (2026-09).
  The SQL is used as written: no template check, no placeholder replacement,
  and passing params alongside it throws. Exists so CMS Builder can hand over
  `DB::whereSql()` output without passing it as `"?", DB::rawSql(...)`.
  Undocumented because it runs raw SQL unchecked; the type hint is the only
  public sign of it.
- **`get()` with a default argument** - de-emphasized; the default applies only
  to missing keys, never stored nulls, which misleads more than it helps in
  docs examples.
- **`DB::connection()`** - `@internal` (2026-07): for code that already knows the
  internals, not a regular-use method. Rule of thumb: methods in DBInternals.php
  are `@internal` unless something outside ZenDB calls them.
- **`DB::phpTimezoneForMysql()`** - `@undocumented`; CMS Builder calls it after
  changing PHP's timezone mid-request.

---

## Deprecation Notices - DECIDED: The `@` on `trigger_error()` stays (2026-08)

`DBDeprecations::logDeprecation()` sends notices as `@trigger_error(...)`. The
`@` mutes PHP's own display *and* its logging, so only a `set_error_handler()`
ever sees them. That is the intent: notices are for handlers that collect them
(CMS Builder's developer log), never for page output or PHP's default error
log. Don't remove the `@` to make PHP log them.

SmartString and SmartArray follow the same rule and state it at the call site;
ZenDB's `logDeprecation()` docblock states it too.

---

## Replay Mode - DECIDED: Benchmarking only (2026-08)

`ZENDB_QUERY_MODE=record` runs the suite live and saves every query result
to `tests/Support/Replay/corpus.php`; `ZENDB_QUERY_MODE=replay` serves the
results back with no server (`composer test:record` / `composer test:replay`,
wiring in `tests/Support/Replay/ReplayHarness.php`). It exists to time
ZenDB's own PHP work with MySQL round trips out of the numbers. It is not a
way to run the suite without a database: CI and normal runs go live, and the
published benchmarks in `docs/performance.md` come from the live probe.

The corpus is gitignored and machine-specific. It goes stale as soon as a
query or result shape changes, and replay then fails with "no recording ...
for query" naming the test; re-record before timing anything.

---

## Empty-Quotes Gap - DECIDED: Keep allowing `''` (2026-08)

`assertSafeTemplate()` strips `''` and `""` before the quote check, so
`WHERE name != ''` runs. That exception is what lets a balanced payload
through: `' OR name=name #'` interpolated into `WHERE name = '$name'` reaches
the guard as two empty-string literals and runs as a tautology. Documented in
[The Empty-Quotes Gap](../security-gotchas.md). Raised again by a 2026-08
security scan, which proposed rejecting every quote and requiring `''` from a
placeholder.

Not doing it. The gap needs one specific shape, and it's the only shape that
survives development:

| Developer wrote | blank value | real value | balanced payload |
| --- | --- | --- | --- |
| `WHERE name = $name` | SQL syntax error | Unknown column 'Alice' | runs |
| `WHERE name = '$name'` | 0 rows, looks fine | guard throws | runs |

Unquoted interpolation is broken for every value a developer would test with,
so it can't ship. Quoted interpolation throws the moment a real value arrives.
What's left is a field that is always blank until a user fills it, such as an
optional filter, where the throw never fires. Digits still throw (`' OR 1=1 #'`
is caught by the standalone-number check) and mysqli refuses a second
statement, so the payload has to be digit-free and single-statement too.

Closing it costs more than it buys: CMS Builder core alone has `= ''` and
`!= ''` in `upload_functions.php`, `upgrade_functions.php`,
`viewer_functions.php`, and two plugins, all of which would start throwing on
upgrade, plus every customer template and third-party plugin we can't see or
fix.

The guard is a string check, not a parser. It reads the finished SQL string and
can't tell which characters the developer typed and which came from a
variable. It catches the common mistake early and loudly; placeholders are
what make interpolation safe. Same reason the identifier gap
(`ORDER BY $sort`) exists and is documented next to this one.

---

## setlocale(): Turkish and Azeri Locales - DECIDED: Not supported (2026-10)

Under a Turkish or Azeri locale set with `setlocale()` (`LC_ALL` or `LC_CTYPE`),
PHP's regular expressions stop matching `I` to `i`, and on PHP 8.1 so do
`strtolower()` and `stripos()`. Code that ignores case can then miss a capital
I. No other locale changes how ASCII is read (checked against all 529 glibc
locales, 2026-10-16), and Windows builds aren't affected. A site that wants
Turkish month and day names can set `LC_TIME` alone, which changes none of
this.

In ZenDB this affects the `/i` patterns that check a query's keywords, such as
the LIMIT guard and JOIN detection. Escaping isn't affected; placeholders
handle that.

---

## CALL Through query() - DECIDED: Won't fix (2026-11)

`DB::query("CALL ...")` returns the procedure's first result set and leaves
the rest unread, so the next query on that connection throws "Commands out
of sync; you can't run this command now" (2014). Plain mysqli does the same.

No change: this is one of many edge cases, and someone who writes a `CALL`
can read the leftover results with mysqli:

```php
$result = DB::$mysqli->query("CALL top_customers()");
$rows   = $result->fetch_all(MYSQLI_ASSOC);
$result->free();
while (DB::$mysqli->more_results() && DB::$mysqli->next_result()) {
    // read past the final status
}
```

Rejected:

- **Reading past the leftover results in `query()`** - a check on every query
  for a statement CMS Builder never sends.
- **Throwing when results are left** - every procedure that returns rows
  sends a final status, so none could run.
- **A `DB::call()` method** - nothing would use it.

---

## Named Locks - DECIDED: withLock(), getLock(), releaseLock() (2026-11)

`DB::withLock()`, `DB::getLock()` and `DB::releaseLock()` use MySQL's
`GET_LOCK()`. The server frees the lock when the connection ends, so a job
that died doesn't leave one held, it works across web servers that share a
database, and it needs nothing beyond MySQL 5.7. `flock()` covers one server
only, and a cache lock needs an expiry time and a cache most installs don't
have.

Why each rule is the way it is:

- **`withLock()` returns a bool, not the callback's value** - most callbacks
  return nothing, so "ran and returned null" and "didn't run" would look the
  same.
- **The name sent to the server is `database.tablePrefix.name`** - two
  installs on one MySQL server get different locks, and two web servers on
  one database get the same one. Nothing in it comes from a file path or a
  host name: a client on replicated servers had a path that differed between
  them.
- **Lowercase, no md5** - MySQL ignores case in lock names and MariaDB
  doesn't. Without the md5 the name can be read in `IS_USED_LOCK()` and the
  process list. Only A-Z are lowercased, with `strtr()`: `strtolower()`
  follows `setlocale()` before PHP 8.2, so two PHP processes could send
  different names for one lock.
- **Over 64 bytes: the first 47 bytes, `~`, and 16 hex characters of the
  md5** - MySQL refuses a longer name with error 4163. Non-ASCII bytes at
  the end of the 47 are removed, so the cut never leaves part of a UTF-8
  character.
- **A wait of `readTimeout` or longer throws** - with `readTimeout` 2, a
  5-second wait on a held name ended with error 2006 after 2 seconds, and the
  connection was unusable afterwards. A `readTimeout` of 0 or less sets no
  limit.
- **A name with `{closure` in it throws** - PHP 8.3 and older return
  `{closure}` from `__FUNCTION__` for every closure, so unrelated code would
  share one lock. The PHP 8.4 form (`{closure:sendQueuedEmails():6}`) has a
  line number in it, which changes when a line is added above the closure,
  and outside a function it has the file's full path, which is different on
  each web server. Refusing both gives the same result on every PHP version.
- **`disconnect()` throws while a lock is held** - every reconnect starts
  with `disconnect()`, and the new connection wouldn't hold the lock, so the
  rest of the job would run without it.
- **`withLock()` throws when the lock is gone after the callback returned** -
  another copy may have run at the same time, and the caller should know.
- **A callback that releases its own lock isn't coded around** - once it
  releases the lock, another copy can run, and `withLock()` reports that when
  the callback finishes. An earlier build released on the mysqli object that
  took the lock, so a callback could release, reconnect and take the name
  again; that was removed.
- **`releaseLock()` returns false on a connection that is gone, and throws
  when the release fails on an open one** - a connection that is gone has no
  lock left to release. "Commands out of sync" (a result is still unread)
  means the connection is open and still holds the lock, so the name stays on
  the list and the caller gets the mysqli error. In `withLock()` an exception
  from the callback is then its `previous`.
- **Held locks are released at shutdown** - a `p:` connection stays open
  after `exit` or a fatal error and keeps its locks until that PHP worker's
  next request. The release is registered from inside a shutdown function, so
  shutdown functions that other code registered directly still see the lock
  held. Destructors and output buffer callbacks run after it.
- **One shutdown function for every connection, a `WeakMap` of the
  connections that took a lock, and a destructor that releases too** - a
  shutdown function that held each mysqli object kept a `new Connection()`
  that took a lock once open until the script ended, and one function per
  connection kept about 970 bytes each for a process that reconnects in a
  loop. The destructor releases the locks of a pooled connection that is
  freed mid-request. It also runs when an application shutdown function calls
  `exit`, which stops PHP before it reaches ZenDB's shutdown function.
- **Three cases on a `p:` connection keep the lock until that PHP worker's
  next request** - a fatal error in the job when an application shutdown
  function calls `exit` (PHP then runs neither ZenDB's shutdown function nor
  destructors), out of memory while a query result is being read (the release
  fails with "Commands out of sync"), and a query that ran past `readTimeout`
  (PHP gets error 2006 while the server session keeps the lock). The docs
  name them. Ending the server session with KILL from a second connection
  was not built.

Rejected:

- **`tryLock()`** - the name didn't say what it does.
- **`hasLock()`** - a check followed by a `getLock()` leaves a gap between
  the two. It can be added later.
- **`lock()` / `unlock()`** - the docs use "lock" for row locks.
- **A default name taken from the caller** - closures, file scope and renamed
  functions give wrong names without an error.
- **Other names for `withLock()`** - `usingLock`, `lockFn`, `runLocked`,
  `lockAndRun`, `synchronized`, `withoutOverlapping`.
- **Chaining** - nothing to chain onto a bool.
- **A check or a docs warning for `withLock()` inside `transaction()`** - a
  lock taken after the transaction has already read can let two sales of one
  item through. A check could only see `DB::transaction()`, and the docs
  can't list every SQL edge case. Take the lock outside and run the
  transaction inside.
- **More than one docs line about clusters** - the lock exists on one MySQL
  server. Multi-primary Group Replication and Galera don't share it and give
  no error.
- **CI probe lines for name case, the 64-character limit, negative waits and
  empty names** - ZenDB changes or refuses those before the server sees
  them, and the test jobs run the lock tests on every server.

---

## Table Return Values - DECIDED: Columns keyed by name, indexes and foreign keys as lists (2026-11)

- `Table::columns()` and `Table::columnDefinitions()` return an array keyed
  by column name. Looking up one column by name is their main use.
- `Table::indexes()`, `Table::foreignKeys()` and
  `Table::foreignKeysReferencing()` return a plain list, with the name in
  each row. The server sometimes picks these names: MariaDB 12.1+ names
  foreign keys `1`, `2`, `3` in every table, so as array keys they became
  ints, and two keys with the same name became one entry.

Rejected:

- **Plain lists for the two column methods** - every caller would search the
  list for the column it wants.
- **Keyed arrays for indexes and foreign keys** - see above.

---

## Table::indexes() - DECIDED: Reads SHOW CREATE TABLE, not SHOW INDEX (2026-12)

- An index's line in SHOW CREATE TABLE is the only place with everything
  needed to add it again. SHOW INDEX leaves out the full-text parser,
  `KEY_BLOCK_SIZE` and the VECTOR settings.
- The same parser reads index lines saved as text: `Table::parseIndexes()`.
- One thing the line leaves out is a type the engine picks by default. An
  index on a MEMORY table is HASH, and `indexType` says BTREE.

Rejected:

- **A separate function that returns only the lines** - callers would match a
  second list to the first by name.
- **Keep SHOW INDEX and add the line from a second query** - two parsers for
  the same thing.
- **A list of allowed words before `KEY`** - Percona prints `CLUSTERING KEY`,
  which wasn't on our list. Any one word counts, except `FOREIGN`.

---

## SELECT 1 FROM - DECIDED: Allowed at the start of a template only (2026-11)

`assertSafeTemplate()` skips the `1` in a template that starts with
`SELECT 1 FROM`, so the usual existence check runs as written. It is a
convenience: `SELECT TRUE FROM ...` passed before and still does, and it is
what to write in a subquery, where the `1` still throws.

Rejected:

- **`SELECT 1` anywhere in the template** - the guard runs on a copy of the
  SQL, and a regex reads that copy differently than MySQL reads the query.
  `\s` matches a newline, and a newline ends a `#` or `--` comment:

  | `$limit` in `"... LIMIT $limit"` | Guard            | MySQL runs                    |
  |----------------------------------|------------------|-------------------------------|
  | `10`                             | passes           | `LIMIT 10`                    |
  | `10 PROCEDURE ANALYSE()`         | throws on the 10 |                               |
  | `#SELECT\n1 PROCEDURE ANALYSE()` | would pass       | `LIMIT 1 PROCEDURE ANALYSE()` |

  A trailing `LIMIT $limit` is the one interpolated value that gets past the
  guard, because only digits pass there. This rule would have let SQL follow
  the digits. On MariaDB 11.3.2 the last row returned the minimum, maximum and
  a value list for every selected column.
- **`SELECT 1 FROM` anywhere in the template** - requiring `FROM` stops the
  `LIMIT` case, since `LIMIT 1 FROM` isn't valid SQL: a fuzz of 292,560
  strings after a trailing `LIMIT` on MariaDB 11.3.2 and MySQL 8.3.0 found
  none that passed the guard and ran. But `SELECT TRUE, #SELECT\n1 FROM DUAL`
  still runs a `1` the guard didn't see, and the fuzz is the only evidence for
  this rule. At the start of a template nothing but whitespace comes before
  the `SELECT`, so it is never inside a comment, and the rest of the template
  gets the same checks as before.
- **`SELECT 1` at the start, without `FROM`** - `SELECT 1.5x` runs as
  `1.5 AS x`, so a number other than 1 passes. And `"SELECT $qty * price ..."`
  passes when it is first tested with a quantity of 1.

What it costs: `"SELECT $flag FROM ..."` as the first words of a template
passes when it is first tested with the value 1. Any other number still
throws.

The regex takes no `/m` flag: `^` has to mean the start of the template, not
the start of a line.

---

## Failed Decryption - DECIDED: Raw bytes, no warning (2026-12)

A MEDIUMBLOB value that doesn't decrypt comes back as its raw bytes and
nothing is raised, as in 0.9.1. Version 1.2.2 raised one `E_USER_WARNING`
per connection ("cannot decrypt MEDIUMBLOB column"), and 1.2.3 removed it.

The warning was raised in four cases and helped in one:

| Case                                           | A read returns    | A warning helps |
|------------------------------------------------|-------------------|-----------------|
| Saved without encryption                       | the correct value | no              |
| `{{column}}` in a SELECT list, decrypted twice | the correct value | no              |
| Junk bytes left by testing                     | the junk bytes    | no              |
| Encrypted with a different key                 | ciphertext        | yes             |

A different key is rare: CMS Builder locks its key setting while any field
is encrypted. CMS Builder also prints an `E_USER_WARNING` on the page,
visitors included, and logs it on every page view. On a site upgraded from
CMS Builder 3.84 to 4.0.0, a few junk test rows put the warning on every
page that queried them.

Rejected:

- **Keeping the warning** - it reports rows that read correctly, on pages
  visitors see.
- **A config callback that receives each failure**, so the caller decides
  where it goes - new API for the one rare case.

---

## Other Ideas Rejected (2026-03)

- **Schema awareness** (cache table schemas, ignore non-column keys, fuzzy column
  suggestions, auto type-cast): silently ignoring non-column keys hides typos,
  fuzzy suggestions are an IDE feature, auto type-casting masks bugs. (The
  narrow encrypted-column type lookup that encryption uses is separate and
  stands.)
- **Query logging methods** (`DB::enableLog()` / `DB::getLog()`): the
  `queryLogger` config callback already handles this.
- **Distributed system features** (connection pooling, caching): ZenDB targets
  single-server sites. That constraint is a feature.
