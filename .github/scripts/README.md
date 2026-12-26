# CI Scripts

PHP scripts run by the workflows in [`../workflows/`](../workflows/). Nothing
here is part of the library. Each script's header docblock has its full usage;
this file lists what each one does.

**Report pages and data pages** - a matrix script that writes a page in
[docs/internal/](../../docs/internal/) writes two files: the page, which holds
the hand-written sections from the heredocs in the script, and with `--data`
its data page in [docs/internal/data/](../../docs/internal/data/), which holds
every result. The commands are at the bottom of each page. The "Generated" date
at the top of both is the day the merge ran, not the day of the CI run, so a page
rebuilt from an older run's results shows today's date.

**Query cache** - a script that times queries turns the query cache off on every
connection it opens (`SET SESSION query_cache_type = OFF`, skipped on MySQL 8.0+,
which has none), or stops when it's on, as `escape-e2e-probe.php` does. The
MariaDB 10.2 to 10.4 images start with it on, and a cached result comes back
before the server parses or runs the statement. A script that checks behavior
leaves the server as the image starts it, so the test suite still runs on
servers that have the cache on.

**Test timing** (`tests.yml`) - times the suite across every PHP x database job
and builds a grid for the run-summary page.

- `ci-timing.php` - parse one job's JUnit XML into a timing JSON
- `ci-timing-summary.php` - merge those JSONs into the PHP x database grid

**DB behavior matrix** (`db-behavior-matrix.yml`) - probes every database image
with plain mysqli (not ZenDB, so the library's own fixes can't hide what the
server returns) and merges the results into
[docs/internal/db-behavior-matrix.md](../../docs/internal/db-behavior-matrix.md).

- `db-behavior-probe.php` - probe one server, print markdown (and optional JSON)
- `db-behavior-merge.php` - merge per-server JSONs into one "who differs" report

**Index rules matrix** (`index-rules-matrix.yml`) - fact-checks the prefix rules
CMS Builder uses when it auto-creates an index (TEXT/BLOB get `(768)`, VARCHAR
gets `min(n, 768)`, everything else none) by running CREATE INDEX on every
text, blob, and varchar shape on every database image. Also checks how each server
prints every kind of index in SHOW CREATE TABLE, and whether that line can be added
back. Results go in
[docs/internal/index-rules-matrix.md](../../docs/internal/index-rules-matrix.md).

- `index-rules-probe.php` - probe one server, print markdown (and optional JSON)
- `index-rules-merge.php` - merge per-server JSONs into one table per question

**FK names matrix** (`fk-names-matrix.yml`) - checks how every database image
names foreign keys and whether `Table::foreignKeys()` and
`Table::foreignKeysReferencing()` report them correctly when two keys share a
name: unnamed keys in two tables (MariaDB 12.1+ names them 1, 2, 3 in every
table), the same explicit name in two tables, composite keys, and a key in
another database.

- `fk-names-probe.php` - probe one server and write JSON, or with `--merge`
  turn the JSON files into one "who differs" report

**Rowid matrix** (`rowid-matrix.yml`) - checks where every database image accepts
`_rowid` in place of a table's primary key column: which key shapes have one,
every place in a statement it can be written, a real column of that name, the
values compared with it, engines and `sql_mode` settings, EXPLAIN against the real
column name, and ZenDB's own methods. Then times 100,000 point lookups written both
ways, as plain queries and as prepared statements.

- `rowid-probe.php` - probe one server and write JSON (`--bench` adds the speed
  test), or with `--merge` turn the JSON files into one grid of every check on
  every server

**Collation matrix** (`collation-matrix.yml`) - compares the utf8mb4 collations
(`general_ci`, `unicode_ci`, `unicode_520_ci`, `0900_ai_ci`, `uca1400_ai_ci`,
and `bin` as the floor) on every database image: which ones each server has,
which one a `CHARSET=utf8mb4` table gets and which query reports that, what
`ALTER TABLE ... CONVERT` does and which algorithm it uses, which statements fail
between two collations and which rewrite fixes them, and which values compare
equal. Then times 33 statements on one table per collation (100,000 rows unless
the `rows` input says otherwise), and converting a table: a CMS list page sorted
by title, its first and last page, the title as `VARCHAR(255)` and as
`MEDIUMTEXT` with a prefix index, and whole-table sorts at three
`sort_buffer_size` values. The `only` input times a subset, and `titles:
wikipedia` sorts English Wikipedia article titles in place of the generated
ones. A second job upgrades MySQL 5.7 to 8.0 and
MariaDB 10.11 to 11.8 on one data directory. Results go in
[docs/internal/collation-matrix.md](../../docs/internal/collation-matrix.md).

- `collation-probe.php` - probe one server and write JSON (`--bench` adds the
  speed test), or with `--merge` turn the JSON files into one report. Several
  files for one server are read as several runs: the checks are compared and the
  speed numbers are the median of the runs

**Exact match matrix** (`exact-match-matrix.yml`) - compares the ways of writing
an exact string comparison (`col = ?`, `CAST(? AS BINARY)`, `BINARY ?`,
`COLLATE utf8mb4_bin`, `LIKE`, the NO PAD collations) on every database image:
which stored/sent pairs each one matches (case, trailing and leading spaces,
U+200B, NUL, accents) per column type, which warn or error, and EXPLAIN, rows
read and lookup speed on a plain, unique and prefix index, for one value and an
IN list. `col = ?` is the baseline the others are compared with. The column
types include the ones that make `col = ?` exact on their own (`VARBINARY`,
`ascii_bin`, `utf8mb4_bin`, the NO PAD collations), with their index sizes, and
a two-column index: a short ASCII code, then a token. Also strings against an INT column and numbers against
a VARCHAR column under strict and non-strict `sql_mode`, and which pairs
collide in a unique index.

- `exact-match-probe.php` - probe one server and write JSON, or with `--merge`
  turn the JSON files into one "who differs" report

**Connect charset matrix** (`connect-charset-matrix.yml`) - checks what
`Connection::openConnection()` sends to set the connection charset and the
session it leaves, on every database image and PHP version, with each image
started several times: default settings, other default charsets,
`skip-character-set-client-handshake`, `init_connect`, and a non-default
collation. Compares with the `src/` of a baseline tag (default `v1.0.0`), and
runs the same connect through ProxySQL. Results go in
[docs/internal/connect-charset-matrix.md](../../docs/internal/connect-charset-matrix.md).

- `connect-charset-servers.sh` - start one container per server variant from
  one image, each on its own port, and write the list as JSON
- `connect-charset-probe.php` - probe every variant in that list and write
  JSON, or with `--proxysql` probe through ProxySQL, or with `--merge` turn
  the JSON files into one "who differs" report

**Version speed test** (`version-matrix.yml`) - the previous release versus the
working copy on the pages from
[docs/performance.md](../../docs/performance.md), so a release can say how much
faster it got.

- `version-probe.php` - composer installs the baseline release into a scratch
  directory with its namespaces suffixed "Old", loads both versions in one
  process, and runs their pages interleaved; separate processes drift more than
  the difference being measured. The baseline pulls the SmartArray and
  SmartString that release resolves to, so each side is the whole stack as an
  install gets it. Gated on identical page bytes and identical statements per
  call, so a difference in the table is PHP-side work and never a round trip

**Escape benchmark suite** (`escape-matrix.yml`, `escape-e2e-matrix.yml`,
`escape-zendb-matrix.yml`) -
measures every MySQL escaping candidate and every way values get into queries,
gated by a byte-identity corpus against a live `real_escape_string()` before any
timing. Results are in [escape-results.md](escape-results.md); the research,
suite methodology, and remaining work are in
[docs/internal/fast-mysql-escape.md](../../docs/internal/fast-mysql-escape.md).

- `escape-corpus.php` - corpus builder, equivalence gates, escape-set canary,
  probe self-check; shared with `tests/Escaping/EscapeEquivalenceTest.php`
- `escape-probe.php` - CPU family: escaper candidates, call-dispatch ladder,
  ZenDB-shaped query-compile cells; one JSON per OS x PHP cell
- `escape-e2e-probe.php` - end-to-end family: interpolation vs prepared vs PDO
  vs hex per DB server, round-trip census, reuse crossover, bulk grid
- `escape-zendb-probe.php` - ZenDB vs raw mysqli vs fresh-prepared mysqli
  (`escape-zendb-matrix.yml`) on real-world page scenarios: detail page (1
  row), widget (5), list page (25 and 100), each consumed as HTML output or
  raw arrays, on news-corpus content; whole-query wall time. The only escape
  script that needs composer install
- `escape-merge.php` - merge probe JSONs from either family into one grid
- `escape-results.md` - committed verdict grid from full CI runs (citable source)

**Non-candidates** - techniques rejected without timing
cells, so future passes don't propose them again: two-string `strtr` (1:1
translation, cannot insert bytes); `sprintf` (transforms placeholders, not
payload bytes); 7-char `addcslashes` (emits octal `\000`/`\032`, which MySQL
parses as NUL + literal digits = corruption; the 5-char list is fine);
separator-joined whole-buffer batch escape (separator collision corrupts data;
array-subject `str_replace` does the same job safely); `serialize`/`json_encode` as
escapers (different escape grammar); type-planned escape skipping for
user-supplied values (only server-sourced dump values may skip by column type);
`mysqli::escape_string` (alias of `real_escape_string`, same C function);
`sodium_bin2hex` (constant-time by design, deliberately slower than `bin2hex`).

**Shared code**

- `ci-lib.php` - helpers used by the scripts above (server sort order); `require`-only, no entry point
