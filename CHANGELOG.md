# Changelog

## v1.3.6 (2026-12-24)

### Core - Database

#### Security: Saved Values No Longer Logged

`Model::save()` wrote every bound value, including password hashes, to PHP's `error_log`.
Clear existing logs after updating.

#### Fixed: Saving to Tables Without an `id` Column (PostgreSQL)

`save()` failed on join tables such as `user_roles`. It now returns `true` when the row has
no primary key column or an ignored duplicate was not inserted.

#### Fixed: Transactions Left Open

`Model::transaction()` rolls back on any `\Throwable`, not only `\Exception`. The connection
pool also rolls back a transaction that its borrower opened and never finished.

#### Fixed: Stale Query Cache Results

Queries with bound values, time or random functions, or row locks are no longer cached.

## v1.3.5 (2026-12-24)

### Core - Database

#### Added: Connection Shortcuts

`Database\Connection` gains `all()`, `resultSet()`, `commit()`, `rollBack()`, and
`getPdo()`. The handles now default to `null`, so using a connection that never
opened no longer throws an uninitialized-property error.

#### Added: Optional Statement Timeout for Web Requests (PostgreSQL)

Set `DB_WEB_STATEMENT_TIMEOUT` (for example `10s` or `2500ms`; a bare number is
milliseconds) to cancel slow queries on public web requests. It is off by default and
never applies to CLI processes or `/admin` paths.

### Core - HTTP and Routing

#### Fixed: `Session::set()` Without an Active `$_SESSION`

Setting a value when the superglobal was missing raised warnings and lost the value.

#### Changed: `/health` Matches Without the Base Folder

In subdirectory mode, container and load-balancer probes calling
`http://localhost/health` directly now reach the route. The router also no longer logs
"No redirect needed" on ordinary requests.

### Core - Utilities

#### Fixed: PHP 8.5 Deprecations in Image Handling

Removed `imagedestroy()` calls, which have had no effect since PHP 8.0.

### Front End

#### Fixed: Toast Close Button Under a Strict Content-Security-Policy

The close button used an inline `onclick`, which a policy without `'unsafe-inline'`
blocks. It is now bound in `scripts.js`.

### Tests

Added coverage for the connection pool, the database session store and handler, session
integrity, session configuration, Markdown negotiation and conversion, connection
shortcuts, the statement timeout, and the health route.

## v1.3.4 (2026-09-16)

### Core — Sessions

#### Fixed: Session Hijacking Protection Never Actually Triggered

`Http\Session::validateSessionIntegrity()` compared the current request's user agent
and IP against `$this->originalUserAgent`/`$this->originalIpAddress` - instance
properties that only get populated inside the same request that first calls
`initializeHijackingProtection()`. Since a brand-new `Session` object is constructed
on every request, those properties were `null` on every request after the first,
which hit an early `return true` ("skip validation") before the comparison could ever
run. In effect, hijacking detection has never functioned in any consuming
application. Fixed by reading the previously-stored values back out of `$_SESSION`
(which persists across requests) instead of instance state. A detected user-agent
mismatch no longer throws an uncaught `RuntimeException` (a 500 for the visitor)
either - it now logs a warning, wipes the compromised session, regenerates the
session ID, and reissues a clean guest session. An IP-address change is logged once
and the stored value is now updated afterward, instead of re-logging on every
subsequent request forever.

#### Added: Pluggable Session Driver, Fixation Hardening, and a Postgres-Backed Store

Session lifetime is now configurable via `SESSION_LIFETIME_SECONDS` (was a hardcoded
24-minute constant), clamped to a sane range by a new `Http\SessionConfiguration`
policy class. `session.use_strict_mode` is now enabled, rejecting client-supplied
uninitialized session IDs (a standard session-fixation mitigation this framework
previously lacked). The old save-path handling unconditionally treated
`session.save_path` as a filesystem directory and could rewrite/clobber it - for a
non-file `session.save_handler` (e.g. Redis) that ini value is a connection string,
not a path, so this is now gated behind `SessionConfiguration::usesFilesystemHandler()`.
A new `SESSION_DRIVER` env var selects the backing store (`files`, `redis`, or
`database`); a production environment configured with a non-durable driver now fails
fast with a `ConfigurationException` instead of silently running on ephemeral
local-disk sessions. The `database` driver is backed by a new, dependency-free
distributed session store built for horizontally-scaled deployments (multiple
pods/workers sharing one Postgres database): `Http\SessionStore` (the storage
contract), `Http\PostgresSessionStore` (implementation, using Postgres advisory
locks for concurrency-safe read-modify-write across processes), and
`Http\DatabaseSessionHandler` (adapts a `SessionStore` to PHP's native
`SessionHandlerInterface`/`SessionUpdateTimestampHandlerInterface`, degrading to a
session miss rather than a fatal error if the store fails).

### Core — Database

#### Fixed: Connections Never Recovered From a Dropped Server Connection

`Database\Connection` had no way to detect or recover from a connection the
database server itself closed (idle timeout, load-balancer reset, managed-Postgres
maintenance) - any query after that point failed until the process restarted. Added
`reconnect()`, `isAlive()` (a `SELECT 1` ping), and `isDisconnectError()` (recognizes
standard MySQL/Postgres connection-lost SQLSTATEs and message patterns). `query()`
and `execute()` now transparently reconnect and retry once on a detected disconnect,
as long as the connection isn't mid-transaction (a dropped connection mid-transaction
can't safely resume - that still surfaces as an error, correctly). `cancelTransaction()`
no longer errors if the handler is already gone.

`Database\ConnectionPool` used to validate every connection eagerly (an extra
`SELECT 1` round-trip on every single check-in) yet still hand out a connection that
died while idle in the pool between check-in and the next checkout. Validation is now
lazy: check-in is cheap (just a last-used timestamp), and `getConnection()` validates
on checkout, attempting a reconnect on a dead connection before discarding it -
skipping the ping entirely if the connection was used within the last 15 seconds. The
pool's default sizing changed from `min 2 / max 10` to `min 1 / max 50`, and the max
is now overridable via `DB_POOL_MAX_CONNECTIONS`.

#### Fixed: Bulk Batch Writes Left the Query Cache Stale

`Model::insertBatch()`, `updateBatch()`, and `deleteBatch()` each committed their
per-chunk transactions without ever calling `clearQueryCache()` afterward, unlike
every single-row insert/update/delete path in the same class - a bulk write could
leave stale pre-write rows readable through the model's query cache. All three now
invalidate the cache after a successful chunk commit, matching the single-row paths.

#### Fixed: Compiled SQL Could Have Escaped Quotes Silently Un-Escaped

`Database\Builders\BuildersTrait::compile()` ran a blanket
`str_replace("''", "'", $sql)` over the entire compiled query string before
returning it - collapsing every literal doubled-single-quote anywhere in the SQL
(inside a raw fragment, a subquery, or an intentionally-escaped string literal) down
to one, which could corrupt query syntax or reintroduce an unescaped terminating
quote. `compile()` now returns the SQL unmodified.

#### Added: Postgres Sessions Pinned to UTC

`Database\Drivers\PgSQL` now runs `SET TIME ZONE 'UTC'` immediately after connecting,
so `NOW()`/`CURRENT_TIMESTAMP`-generated values have a known, consistent source
timezone regardless of the target server's own configured timezone - previously that
source was ambiguous and could legitimately differ between environments.

### Core — HTTP

#### Added: CIDR Support for Trusted Proxies

`Http\Client`'s trusted-proxy list only matched an exact IP string. Added
`isTrustedProxy()`/`ipMatchesCidr()` (IPv4 and IPv6, via `inet_pton` byte/bit-mask
comparison) so a whole subnet (e.g. `10.0.0.0/8`) can be trusted at once - the
realistic need for any containerized deployment where the proxy's IP varies within a
pod-network CIDR rather than being one fixed address. Exact-IP entries still work
unchanged.

#### Fixed: `Response::json()` Could Silently Return an Empty Body

`json_encode()` returns `false` - with no exception and no error - the instant any
string in the payload contains invalid UTF-8 bytes, which `echo`'d as a silently
empty response body. `Response::json()` now passes `JSON_INVALID_UTF8_SUBSTITUTE`
(replaces invalid sequences instead of failing outright) and `JSON_UNESCAPED_SLASHES`
(smaller, more readable output for any payload containing URLs).

#### Added: Markdown Content Negotiation

Public pages can now be served as `text/markdown` to a requester that explicitly asks
for it (`Accept: text/markdown` with a positive quality value, per RFC 7231) - the
emerging pattern for making a site's content directly readable by AI agents/LLM
tooling without HTML markup in the way. New `Middleware\MarkdownNegotiationMiddleware`
buffers the normal HTML response, and if the request qualifies
(`Http\MarkdownNegotiation::isRequested()` - `GET` only, outside a small excluded-path
list, correct `Accept` header), converts it via a new dependency-free
`Utilities\Text\MarkdownConverter` (HTML-to-Markdown over `DOMDocument`: extracts
`<title>`/meta description/OG-image into YAML frontmatter and any
`application/ld+json` into a trailing fenced block, strips chrome elements, renders
headings/lists/tables/code/links/images/inline emphasis with correct escaping) and
swaps in Markdown-appropriate headers via `Http\MarkdownResponseTransformer` (content
type, merged `Vary: Accept`, stale-header invalidation). Falls back to the original
HTML untouched if the response isn't eligible for conversion.

### Core — Routing & Bootstrapping

#### Fixed: `Router::getUrl()` Could Warn or Fatal on a Malformed Request URI

`parse_url()` can return `null` for a malformed URI, and passing that straight into
`rtrim()` raises a deprecation warning under PHP 8.1+ (heading toward a hard
`TypeError`); a missing `HTTP_HOST` (CLI, tests) produced an undefined-array-key
notice besides. `getUrl()` now falls back to `/` for a non-string `parse_url()`
result and treats a missing host as not `localhost`, with identical routing
semantics otherwise.

#### Fixed: The Fallback Autoloader Threw on a Class It Couldn't Resolve

`Boot.php`'s `spl_autoload_register` callback threw a custom exception whenever it
couldn't resolve a class by file path - but PHP calls every registered autoloader
(Composer's, then this one) before giving up, so any legitimate `class_exists()` /
`method_exists()` existence check on a genuinely-missing class crashed instead of
returning `false`, defeating the point of an existence check. It now simply returns
without requiring anything on a miss, letting PHP's own "Class not found" fatal (or a
graceful `false`) proceed as intended.

#### Added: `Config::__get()` and a Timezone Bootstrap Utility

`Config` gained a `__get()` magic accessor so code holding only a `Config` service
instance can read one top-level key directly (`(new Config())->timezone`) without
going through the fuller, recursively object-cast `get()`. `Controller`'s
baseUrl/imgUrl/assetsUrl resolution is now defensive against a missing/partial
`site` config block (casts + null-safe `parse_url()` + sane fallbacks) instead of
warning/erroring. A new `Bootstrap\TimezoneResolver` applies the app's runtime
default timezone once per request - first from static config (works pre-install, no
database needed), then overridden by a live admin-configurable settings value if
present, degrading gracefully if that lookup isn't available.

### Core — Utilities

#### Fixed: Large Images Could Trigger an Uncatchable Out-of-Memory Fatal

`Utilities\Image\ImageTrait` validated an image's dimensions only *after* calling
`imagecreatefromstring()` - which had already allocated a full decompressed
truecolor bitmap into memory. For a sufficiently large image that's an uncatchable,
process-level PHP memory-exhaustion fatal, not a normal exception. Dimension and an
estimated memory footprint (width × height × bytes-per-pixel, with headroom) are now
checked via the cheap, header-only `getimagesizefromstring()` before the decode call,
raising `memory_limit` up to a capped ceiling if needed or failing gracefully with a
clear error if the image still won't fit.

#### Fixed: Upload Failures Gave No Actionable Reason

`Utilities\Upload\FileManipulatorTrait::moveFile()` reported a single generic
"failed to move" message regardless of cause. It now inspects and reports the actual
reason (temp file gone, destination directory missing/not writable, a PHP upload
error code, an unreadable temp file). `ensureDirectoryExists()` no longer treats a
`mkdir()`/`chmod()` race (another process creating/fixing the directory first) as
fatal, and fails explicitly, rather than misleadingly, when the whole parent chain
turns out to be unwritable (e.g. a root-owned mounted volume).

#### Removed: Per-Request Disk Logging From Pagination

`Utilities\Pagination\Pager`/`PagerConfig`/`PagerTrait` logged to a file on nearly
every setter call and on `render()` - up to 5-6 `fopen`/`fwrite` calls per paginated
page view, on a component exercised by nearly every request. That logging machinery
(and its `enableLogging`/`logFileName` config) has been removed entirely.

#### Added: `Str::displayDateTime()`

Formats a UTC-sourced datetime string (e.g. a Postgres `NOW()`-generated value, now
pinned to UTC per the `PgSQL` driver fix above) into the app's current default
timezone. Deliberately not for a PHP-generated timestamp (`Core\Model`'s default),
which is already in local time - the docblock calls this out explicitly to prevent a
double-conversion bug.

## v1.3.3 (2026-08-11)

### Core — Database Cache

#### Fixed: Admin and AJAX Screens Could Serve Stale Query-Cache Results

`Core\Model::initializeQueryCache()` built its cache config from hardcoded
`CACHE_LIFETIME`/`CACHE_DIRECTORY` constants plus an inline array, with no way
for a request to opt out - every `SELECT`/`SHOW`/`DESCRIBE`/`EXPLAIN` query was
cached for a flat 1 hour regardless of context. Confirmed on a consuming
application (Carikno): admin list screens kept showing content up to an hour
stale after a write from a background worker or another pod. `Config\Database`'s
`getCacheConfig()` now accepts the current request URI (defaulting to
`$_SERVER['REQUEST_URI']`) and disables caching whenever the path contains a
complete `/admin/` segment, so it still works when the app is hosted below a
base path. `Core\Model` now pulls its cache config from
`Config\Database::getCacheConfig()` instead of the removed hardcoded constants.

### Icon System

#### Added: 15 New Glyphs

`pi-bolt`, `pi-eye-slash`, `pi-map-marker`, `pi-play`, `pi-refresh`,
`pi-sparkles`, `pi-spinner`, `pi-unlink`, plus `pi-envelope`, `pi-equals`,
`pi-exclamation-triangle`, `pi-info-circle`, `pi-times`, `pi-warning`,
`pi-warning-circle` - the latter 7 were already referenced by a consuming
application's (Vertext's) admin views with no glyph ever defined for them in
this shared icon system, so they rendered invisible; added here as the
canonical source rather than only patched downstream. `Public/assets/css/icons.css`
bumped to `?v=2`.

## v1.3.2 (2026-08-06)

### Core — HTML Minifier

#### Fixed: Admin Pages Could Crash Rendering Any Sufficiently Large Page

`TypeError: preg_replace(): Argument #3 ($subject) must be of type array|string, null given`.
`Core\Utilities\Text\HTML::minifyWhitespace()` (and several sibling methods) chain multiple
`preg_replace()`/`preg_replace_callback()` calls over the full rendered page; on large-enough input
one of those calls can hit PHP's internal PCRE backtrack limit and return `NULL` rather than
throwing, and every following call in the chain then crashed trying to use that `NULL` as its
subject. Confirmed on a consuming application (Carikno): a form with two dropdowns totaling
~13,000 `<option>` tags. Every such call now falls back to its unmodified input on `NULL`, so an
oversized page degrades (slightly less compact whitespace) instead of crashing outright.

## v1.3.1 (2026-08-05)

### Core — Router

#### Fixed: `Router::match()` Logged Route-Timing Noise On Every Successful Request

`Router::match()` unconditionally wrote "Accessing route: ..." and "Route matching took: ...
seconds" to the log file for every single successfully-matched request, regardless of environment -
on any site with meaningful traffic this drowned out genuine errors in the shared log file. Only the
failure path ("No matching route found for URL: ...") is actually worth logging; the success-path
lines are removed.

## v1.3.0 (2026-07-23)

### Core — Cache

#### Fixed: A Write Through `Core\Model` Wiped the Entire Query Cache, Not Just the Affected Table

`Core\Cache\QueryCache`'s cache filenames were keyed only by an MD5 hash of the SQL text plus its
bound params, with no table name embedded anywhere in the key. `clearTableCache($table)` already
existed and globbed `*{$table}*` against the cache directory, but since no filename ever actually
contained a table name, it was a silent no-op for any real table - so `Model::clearQueryCache()`
(called from every `save()`/`update()`/`delete()`) fell back to wiping the *entire* cache directory
on every single write, regardless of which table the write touched. Found while investigating a
consuming application (Carikno) where an unrelated table's high-frequency writes were repeatedly
flushing every other cached query on the site.

`QueryCache::generateKey()` now extracts every bare table name a query's `FROM`/`JOIN` clauses
reference (safe because `Core\Model`'s query builder never quotes table identifiers) and embeds
them in the cache filename, so `clearTableCache()` now genuinely scopes invalidation to the cache
entries a write to that table could actually affect. `Model::clearQueryCache()` now calls
`clearTableCache($this->table)` instead of a blanket `clear()`. New test coverage:
`tests/Core/Cache/QueryCacheTest.php`.

Known limitation: invalidation still uses substring glob matching, so a table name that is a pure
substring of another table's name (e.g. a hypothetical `listings` vs `marketplace_listings`) could
over- or under-invalidate - worth keeping in mind when naming tables in a consuming application.

### Core — Utilities

#### Fixed: GD Could Crash the Whole PHP Process on Certain Animated WebP Images

GD's WebP decoder can hit an unrecoverable, uncatchable `gd-webp cannot allocate temporary buffer`
fatal error on certain animated WebP images, crashing the whole PHP process even though
`getimagesizefromstring()` reported perfectly reasonable dimensions for the same file (found via a
real crawled marketplace product image in a consuming application). GD only ever decodes a WebP's
first static frame anyway, so `Core\Utilities\Image\ImageTrait.php` now detects the RIFF/WEBP
container's `ANIM` chunk signature and rejects the image gracefully before ever calling the
function that crashes, instead of relying on GD to fail safely on its own.

## v1.2.9 (2026-07-10)

### Core — Template

#### Fixed: Template Engine Used `eval()` for Every `{% if %}` / `{% while %}` Condition

`Core\Template\ParserTrait::evaluateCondition()` and `evaluateConditionInLoop()` built a PHP
expression string by substituting each template variable's value in as a PHP literal (a quoted
string, a number, `true`/`false`/`null`) and then ran it through `eval("return ($condition);")`.
Any value that could reach a `{% if %}`/`{% while %}` condition - directly, or via a filter chain -
became live PHP source the moment it was substituted in as a string literal; a value containing an
unescaped quote followed by arbitrary PHP was executed, not compared. No consuming application was
found to pass genuinely attacker-controlled data into a condition today, but the risk was structural
to the design, not dependent on any particular call site staying "safe" forever.

Replaced `eval()` with `evaluateSafeExpression()`, a small recursive-descent parser/evaluator
(`tokenizeExpression()` + `parseExprOr/And/Equality/Comparison/Unary/Primary()`) that only
understands the grammar these two callers actually produce: quoted string/number/`true`/`false`/
`null` literals, comparison operators (`==`, `!=`, `===`, `!==`, `<`, `>`, `<=`, `>=`), logical
operators (`&&`, `||`, `!`), and parentheses. No function calls, no variable access, no assignment -
there was never a legitimate need for arbitrary code execution here. Malformed input throws
`\RuntimeException`, caught by both callers and treated as `false`, matching `eval()`'s previous
fail-safe-on-parse-error behavior exactly.

#### Added: Automatic Output Escaping for `{{ variable }}`

`{{ variable }}` substitution across every code path in `ParserTrait` (`parseNestedProperties()`,
`resolveExpressionValue()`, `parseArray()`, `parseTemplate()`'s scalar-replacement step, and both
`{% foreach %}` variable-substitution paths) cast values to string with no escaping at all - any
HTML metacharacter in the value rendered as literal markup. Since templates commonly render
API/database-sourced data, this made stored and reflected XSS the default outcome for every `{{ }}`
placeholder in every Phuse-based application, not an opt-in risk.

Added `escapeForOutput()` (`htmlspecialchars($value, ENT_QUOTES, 'UTF-8')`) as the shared encoder
for all of the above call sites, and a `Core\Template\SafeHtml` wrapper class for the narrow case
where a value is genuinely pre-rendered, trusted HTML (nested `render()` output, sidebar/navbar
markup, generated `<link>`/`<script>` tags) - `escapeForOutput()` passes a `SafeHtml` instance
through unescaped via `__toString()`. The pre-existing `{!! variable !!}` raw-output syntax (added
in v1.2.1) is unaffected and remains the documented way to render trusted HTML from template data;
this change only closes the gap where the *default*, unmarked `{{ }}` syntax was silently unescaped.

Also added `escapeForScriptContext()` for the separate substitution path used inside protected
`<script>`/`<style>` blocks (`restoreHtmlBlocks()`), where a value sits inside developer-authored
quotes (e.g. `const apiUrl = "{{apiUrl}}";`). HTML-escaping is the wrong tool in that context - it
doesn't stop a value from breaking out of the JS string via an unescaped quote/backslash.
`escapeForScriptContext()` uses `json_encode()` (stripped of its own surrounding quotes) instead,
whose slash-escaping also prevents a literal `</script>` in the value from closing the tag early.

**Upgrade note for existing templates**: any `{{ variable }}` that was relying on the old unescaped
behavior to render pre-built HTML must switch to `{!! variable !!}` or wrap the value in
`new Core\Template\SafeHtml($html)` before passing it to the template. Everything else - the
overwhelming majority of template variables, which hold plain text - needs no changes and is simply
now protected against XSS by default.

### Core — Security

#### Added: `CSRFMiddleware`

No CSRF check ran unless a controller action explicitly called one - correct behavior depended on
every state-changing action remembering to opt in. Added `Core\Middleware\CSRFMiddleware`,
validating a `csrf_token` POST field or `X-CSRF-Token` header against `Core\Security\CSRF` on every
non-GET/HEAD/OPTIONS request, and wired it into `Core\Base::run()`'s middleware stack (after
`SecurityHeadersMiddleware`) so it applies by default across an entire application with no per-route
changes. Requests carrying an `Authorization` header are exempt - Bearer/API-key auth is a
cookie-independent scheme a cross-site page cannot forge, so CSRF protection is inapplicable to it
by definition; enforcing it anyway would just reject legitimate non-browser API clients. Consuming
applications that already validate CSRF manually per-action are unaffected - `CSRF::validateToken()`
doesn't consume the token, so the middleware's check and a controller's own check compose safely.

#### Added: `Core\Security\Nonce`

Added `Core\Security\Nonce::get()`, generating one cryptographically random, base64-encoded nonce
per request and caching it for the request's lifetime, so the same value can be reused both in a
CSP `script-src` header and in matching `<script nonce="...">` attributes - the browser only
executes an inline script whose `nonce` attribute matches the one in the header. This is scaffolding
for a future nonce-based CSP alternative to the current SHA-256 hash allow-list
(`SecurityHeadersMiddleware`): the class is self-contained and not yet called from anywhere in
`Core\` or wired into any middleware, so it has no effect on request handling as shipped.

### Core — Session

#### Fixed: Session Cookie `Secure` Flag Was Hardcoded `true`

`Core\Http\Session`'s `SESSION_COOKIE_SECURE` constant was unconditionally `true`, so
`session_set_cookie_params()` always marked the session cookie `Secure` regardless of whether the
request actually arrived over HTTPS. Browsers refuse to store a `Secure` cookie set over plain HTTP,
so this silently broke session persistence (login, flash messages, CSRF tokens) on any non-HTTPS
deployment - most commonly local development.

Replaced the constant with `isSecureConnection()`, which checks `$_SERVER['HTTPS']`,
`X-Forwarded-Proto` (for requests behind a reverse proxy/load balancer), and port 443, and returns
`false` outright under CLI (no HTTPS concept applies). Production HTTPS deployments keep the
`Secure` flag exactly as before; HTTP deployments now get a working session cookie instead of a
silently-dropped one.

### Core — Configuration

#### Added: `.env` File Support

No mechanism existed for reading environment variables from a `.env` file - secrets had to be
hardcoded directly into versioned `Config/Config.php`. Added `Core\Env`, a minimal parser (no
Composer dependency exists in this project, so no `vlucas/phpdotenv`) that loads `KEY=value` pairs
from `ROOT.'.env'` into `getenv()`/`$_ENV`/`$_SERVER`, called once from `Core\Boot.php` before
anything else (Config, helpers) might read from it. A missing `.env` file is not an error -
applications that set real environment variables outside PHP (web server, container) are unaffected.

### Core — Routing

#### Fixed: Route Cache Had No Invalidation

`Core\Router` cached the compiled route table to `Cache/routes.cache` and loaded it unconditionally
on every request if the file existed, with no check against whether `Config/Routes.php` (or a
module's route registration) had changed since. A newly added or edited route was silently shadowed
by the stale cache until someone manually deleted the file on the server - the exact class of bug a
route cache exists to avoid, not cause.

Route caching is now **off by default** (`$enableRouteCache = false`): registering routes from
config on every request is a handful of array builds and small regexes, and real PHP speedup comes
from OPcache on the `.php` files themselves, not from re-serializing this array. If re-enabled,
`loadRoutes()` now self-invalidates by comparing the cache file's mtime against the newest mtime
among `Config/Routes.php`, `Config/Config.php`, and any file under `Config/Routes/*.php` - an
unreadable config directory is treated as "always stale" (fails safe toward re-registering routes,
never toward serving a shadowed cache).

### Core — HTTP Client

#### Improved: `Core\Http\Request` Error Messages and Default Timeout

A failed `fopen()` against a remote URL only ever raised a generic "Failed to open stream for URL"
`RuntimeException`, discarding PHP's own `error_get_last()` detail (connection refused, DNS failure,
TLS error, etc.) - every failure mode looked identical from the outside. Both the initial request and
the post-token-refresh retry now append that detail when available, or a explicit
"upstream did not respond in time or refused the connection" note when it isn't.

Also added a 45-second default `timeout` stream option (only applied if the caller hasn't already
set one via `setOptions('timeout', ...)`), bounded below the common 60-second reverse-proxy gateway
timeout so a slow upstream fails with this framework's own JSON error format instead of the gateway
killing the connection first and returning a raw, framework-bypassing 504.

### Core — Pagination

#### Fixed: `Pager::renderPageLink()` Double-Encoded HTML Entities

The active-page and default page-link branches both ran `$text` through `htmlspecialchars()` before
output. `$text` is always framework-controlled (a plain page number, or a nav entity like `&raquo;`
passed in via `PagerConfig`) - never user input - so escaping it a second time turned `&raquo;` into
the literal, visible text `&raquo;` instead of rendering the »  character. Removed the redundant
escaping; `$url` (still genuinely built from request state) keeps its `htmlspecialchars()` call.

### Core — Middleware

#### Updated: `SecurityHeadersMiddleware` CSP Comment Generalized

Documentation-only change: the CSP hash allow-list comment previously referenced Vertext by name as
the only consumer of the allow-listed inline script; reworded to describe the mechanism generically
since any Phuse application shipping that exact script benefits, and the entry is harmless dead
weight in one that doesn't.

## v1.2.8d (2026-07-08)

### Core — Middleware

#### Added: `SecurityHeadersMiddleware`

No security-header logic (`Content-Security-Policy`, `X-Frame-Options`, `X-Content-Type-Options`,
`Referrer-Policy`, HSTS) existed anywhere in the framework itself - applications had to set these
per-controller, and `Core\Middleware\MiddlewareStack::add()` was already wired into
`Core\Base::run()` but nothing ever called it in practice. Added `Core\Middleware\SecurityHeadersMiddleware`,
applying a strict baseline (no `unsafe-inline`) to every response, plus `Strict-Transport-Security`
when the application's `https` config flag is `true`. `Core\Base::run()` now adds it to the
middleware stack automatically, so every route in every Phuse-based application - any controller,
any surface - gets these headers with zero per-route or per-app changes. An application that needs
a different policy (e.g. an admin panel relying on inline scripts) can still override individual
headers afterward in its own controller, since a later `header()` call for the same header name
replaces the earlier one.

## v1.2.8c (2026-07-07)

### Core — Template

#### Fixed: Template Cache Never Actually Served a Cached Copy

`Core\Template\Parser::render()` computed a cache key for the template+data combination,
immediately deleted any existing cache file for that key ("force cache invalidation"), and then
always re-rendered and re-parsed from scratch before re-storing. `Core\Cache\TemplateCache`'s
`hasValidCache()` and `getCached()` methods - the actual read side of the cache - were fully
implemented but never called from `render()` or anywhere else in the codebase, so every request
paid the full template-compile and minify cost regardless of `Config\Template::$enableCache`.

Fixed `render()` to check `hasValidCache()` first and serve `getCached()` directly when a valid,
unexpired entry exists for the exact template+data key, only falling through to a full render when
the cache is missing or stale. No changes needed to `TemplateCache` itself. `generateKey()` already
incorporates the template's `mtime` and a hash of the render data, so the cache still correctly
invalidates whenever the template file or the data passed to it changes.

### Core — Output

#### Added: Transparent Gzip Compression

No response compression existed anywhere in the framework - confirmed via a full grep of `Core/`
for `Content-Encoding`, `ob_gzhandler`, and related terms. Added a single `ob_start('ob_gzhandler')`
call at the top of `Core\Base::run()`, guarded by `extension_loaded('zlib')` and
`!ini_get('zlib.output_compression')` to avoid double-compression on servers that already gzip at
the php.ini/webserver level. `ob_gzhandler` auto-negotiates `Accept-Encoding` per PHP's built-in
logic, so clients that don't support compression are unaffected. This wraps every response any
Phuse-based application produces - any route, any controller - with zero per-route changes.

## v1.2.8b (2026-07-06)

### Core — Database

#### Fixed: `whereIn()` Silently Broke `update()` and Could Drop Conditions on `delete()`

`Core\Database\Builders\BuildersTrait::compile()`'s `UPDATE` branch only ever appended
`$this->queryWhere` to the compiled SQL, never `$this->queryWhereIn` - so a bare
`->whereIn(['id' => $ids])->update([...])` (no accompanying `->where()`) compiled to
`UPDATE table SET col=:param_1` with no `WHERE` clause text at all, while the query's bind array
still held the `:id_param0`, `:id_param1`, ... values `whereIn()` had added. PDO rejected the
mismatched bind count with `PDOException: SQLSTATE[HY093]: Invalid parameter number`. Found via a
consuming project's "bulk move/delete by id list" endpoint, which is exactly this pattern.

`BuildersTrait::delete()` had a related but distinct bug: it explicitly *prioritized*
`queryWhereIn` over `queryWhere` whenever both were present (`->where('status','x')
->whereIn(['id'=>[...]])->delete()`), silently discarding the plain `where()` condition instead of
ANDing the two together - so a delete meant to be scoped by both conditions would delete every row
matching the ID list regardless of status.

Both are fixed by reusing the same combine-with-AND logic the `SELECT` branch already used
correctly (`compile()` lines ~624-628): if both `queryWhere` and `queryWhereIn` are non-empty,
rewrite `queryWhereIn`'s leading `WHERE` to `AND` and concatenate both. Verified against a live
Postgres database (SELECT/UPDATE/DELETE, `whereIn()` alone and combined with `where()`, with a
transaction rollback for the destructive delete tests) - all four combinations now compile correct
SQL with matching bind counts.

## v1.2.8 (2026-07-02)

This release was originally scoped as Validator rules + middleware implementations + a
testing/CI push (per the v1.2.7 roadmap). Writing that new test coverage surfaced six
previously-undiscovered, unrelated correctness bugs across the Database, Cache, Security, and
HTTP layers - all fixed here alongside the planned work.

### Core — Database

#### Fixed: MySQL Query Builder Never Actually Worked

`Core\Database\Builders\MySQL` declared `implements BuildersInterface` but never implemented
`compile()`/`resetQuery()` - they existed only as dead, accidentally-commented-out code inside
`BuildersTrait` (the tail of an old implementation got swallowed into a docblock that never
closed with `*/`) and as `PgSQL`-only overrides. Since `Config/Database.php`'s own default driver
is `mysql`, and `compile()` runs on essentially every `Model` query, **a fresh Phuse install using
its own default config fataled on the first database query** with "Class MySQL contains 2
abstract methods and must therefore be declared abstract."

Fixed by moving `compile()`/`resetQuery()` into `BuildersTrait` (both methods are fully
dialect-agnostic - pure string concatenation over shared query-segment properties, nothing
Postgres-specific) so every driver picks them up automatically. Removed the now-redundant
duplicate copies from `PgSQL.php`.

#### Fixed: Connection Failures Were Invisible, Causing a Shutdown-Time Fatal

Three compounding bugs, only fully exposed once a real database became available to test against:

1. `Drivers\MySQL::connect()`/`Drivers\PgSQL::connect()` caught `PDOException` and just `echo`ed
   it instead of rethrowing - a failed connection left the driver's internal `$db` silently `null`
   with no signal to the caller.
2. `Connection::__construct()` stored whatever `getDB()` returned without checking it was actually
   a `PDO` instance, so a `Connection` object could "successfully" construct while wrapping a null
   handler.
3. `Connection::__destruct()` explicitly set `$handler = null` "for cleanup" - redundant (PHP
   already closes PDO connections when the object is garbage collected) and actively harmful: if
   PHP's shutdown sequence destructed a pooled `Connection` before the `Model` that owned it, the
   `Model`'s own destructor would later call `ConnectionPool::returnConnection()` on that
   already-nulled `Connection`, and `isConnectionValid()`'s `$connection->query('SELECT 1')` would
   fatal with "call to a member function prepare() on null." This is a `\Error`, not an
   `\Exception`, so `ConnectionPool`'s existing `catch (\Exception $e)` blocks never caught it.

Fixed: both drivers now let `PDOException` propagate; `Connection::__construct()` throws a clear
`DatabaseException` if the handler isn't a valid `PDO` instance; the hazardous `__destruct()` was
removed entirely; and `ConnectionPool::createConnection()`/`isConnectionValid()` now catch
`\Throwable` instead of `\Exception` as defense-in-depth.

### Core — Cache

#### Fixed: `FileCache::isCacheValid()` Always Reported Cache Misses

`isCacheValid()` called `readCacheFile($filePath, false)` to check an entry's expiry, but
`$unserialize = false` returns the **raw serialized string**, not an array - so
`$cacheData['expires_at']` was an illegal string-offset access, not a real field lookup, and
always evaluated falsy. Every `set()` followed by a `get()` reported a miss, even immediately
after writing. Fixed to unserialize before checking expiry.

#### Fixed: `CacheManager::createMemoryConfig()`/`createFileConfig()` Presets Had No Effect

Both passed snake_case option keys (`default_driver`, `use_file_locking`, `file_permission`,
`default_ttl`) to `CacheConfig`, whose actual properties are camelCase (`defaultDriver`,
`useFileLocking`, `filePermission`, `defaultTtl`). `property_exists()` silently failed the
match, so neither preset ever actually configured anything - `createFileConfig()` "worked" only
by coincidence, since its intended values matched `CacheConfig`'s hardcoded defaults anyway.

### Core — Security

#### Fixed: `Encryption` Was Completely Non-Functional

Two independent, compounding bugs:

1. `generateKey()` derived a key via `SHA-512` (64 bytes), but `aes-256-cbc-hmac-sha256` requires
   an exact 32-byte key - `openssl_encrypt()` rejected every call with "invalid key length."
2. Even with a correctly-sized key, `aes-256-cbc-hmac-sha256` itself fails under
   `openssl_encrypt()`/`openssl_decrypt()` with "cipher operation failed" on OpenSSL 3.x's default
   providers - it's listed by `openssl_get_cipher_methods()` but not actually usable through PHP's
   simple encrypt/decrypt API in this configuration.

Fixed: `generateKey()` now uses `SHA-256` (32 bytes, the exact length `aes-256-cbc` needs), and
`CIPHERING` changed to `aes-256-cbc` - the standard, fully-supported equivalent. Anything
encrypted with a pre-1.2.8 build was never successfully encrypted in the first place, so there is
no data-migration concern. `decrypt()`'s return type widened from `string` to `string|false` to
reflect CBC's legitimate padding-validation failure (wrong key/IV, tampered ciphertext) as an
expected outcome rather than crashing with a `TypeError`.

### Core — HTTP

#### Fixed: `URI::makeURL()` Failed On Every Call

The first entry in `URI::PATTERN` (`'&#\d+?;'`, meant to strip numeric HTML entities) contains a
literal `#`, which prematurely closed the `#...#` delimited regex `makeURL()` wrapped every
pattern in, turning the rest of the pattern into invalid regex modifiers and making
`preg_replace()` return `null`. Fixed by switching the delimiter to `~` (none of the pattern
bodies contain one).

#### Fixed: `Controller::redirect()`'s `never` Return Type Was Unenforceable

`Core\Http\URI::redirect()` always exits or throws on every path, but was typed `: void` -
PHPStan couldn't verify `Controller::redirect()`'s own `: never` contract through the delegated
call. Changed `URI::redirect()` to `: never` to match its actual behavior.

### Core — Validator (`Core\Utilities\Validator\ValidatorTrait`)

New rules: `date(value, format)`, `datetime(value, format)`, `uuid(value)`,
`fileType(value, allowed[])`, `fileSize(value, maxBytes)`, `confirmed(value, confirmationValue)`,
`distinct(value)`, `json(value)`, and `unique(value, table, column, ignoreId, idColumn)` - the one
DB-backed rule, implemented via `Core\Model` rather than a new query abstraction.

### Core — Middleware (`Core\Middleware\`)

Four new `MiddlewareInterface` implementations for the `MiddlewareStack` pipeline:

- **`RateLimitMiddleware`** - configurable window/max-attempts, backed by `CacheManager`
- **`TrimStrings`** - recursively trims `$_GET`/`$_POST` string values
- **`ConvertEmptyStringsToNull`** - recursively converts empty strings to `null`
- **`LogRequest`** - logs method/URI/duration via `Core\Log`

### Testing

Added `tests/Core/Utilities/Validator/ValidatorTest.php`,
`tests/Core/Security/EncryptionTest.php`, `tests/Core/Cache/CacheManagerTest.php`,
`tests/Core/Http/{SessionTest,InputTest,URITest,ResponseTest,ClientTest}.php`, and
`tests/Core/Database/Builders/BuildersTest.php` - all six bugs above were found while writing
these (the connection-lifecycle bug specifically surfaced once a real database was available to
run `ModelTest`/`ControllerTest`/`ValidatorTest::testUniqueRule` against - it doesn't reproduce
against the abstract-class fatal or a fully unreachable DB, only mid-suite against a live one).
`ClientTest` specifically regression-tests the v1.2.5 `setTrustedProxies()` IP-spoofing fix.

### CI

Added `.github/workflows/tests.yml` - PHPUnit on push/PR across a PHP 8.2/8.3 matrix, with a MySQL
service container and a `test_table` schema so `ModelTest`/`ControllerTest`/
`ValidatorTest::testUniqueRule` exercise real queries instead of gracefully skipping.

### Dev Tooling

- `composer.json`: added `"require": {"php": ">=8.2"}`, dev dependencies `phpstan/phpstan` and
  `friendsofphp/php-cs-fixer`, and `test`/`analyse`/`cs-check`/`cs-fix` scripts
- `phpstan.neon` at level 3 with a generated `phpstan-baseline.neon` suppressing pre-existing
  findings, so the tool starts clean and only flags new regressions going forward
- `.php-cs-fixer.php` configured (PSR-12 + strict-types enforcement) but not yet applied
  codebase-wide - unlike PHPStan, php-cs-fixer has no baseline-suppression mechanism, and a full
  reformat of 137 files is left for a deliberate, separately-reviewed pass
- **Fixed `.gitignore`**: `composer.json`, `composer.lock`, and `.github/` were listed as ignored
  and had never actually been committed - meaning this release's own CI workflow and dev
  dependencies would have been silently invisible to git. Also, the unanchored `Cache/`/`Session/`/
  `Logs/` patterns matched directories of those names anywhere in the tree (not just the repo
  root), silently hiding `tests/Core/Cache/` (added in this release) from git; anchored with a
  leading `/` and removed the now-unnecessary `!Core/Cache/` exception.

### CI — Fixed a `localhost` vs `127.0.0.1` Connection Failure

`Config/Database.php`'s default host was `'localhost'`. On Linux, PHP's PDO MySQL driver treats
the literal string `"localhost"` specially and attempts a **Unix domain socket** connection instead
of TCP - but GitHub Actions' MySQL service container is only reachable via TCP port-forwarding, so
there's no socket file on the runner. This surfaced as `ControllerTest::testModelCreation`/
`testModelAlias` throwing `DatabaseException: Database connection could not be established` in CI
only (never locally on Windows, where `localhost` doesn't trigger socket-mode), while ~30 other
`ModelTest` methods with `try/catch` skip-guards silently skipped instead of erroring - a jump from
1 skip locally to 33 in CI. Fixed by changing the default host to `127.0.0.1`.

### Testing — Full Suite Green (14 errors + 27 failures + 2 risky, found via CI)

The CI workflow above ran the pre-existing (not newly added) test suite for the first time and
surfaced a long-standing backlog of failures that had never been fixed locally. Root-caused and
fixed all of them - a mix of real source bugs and outdated test expectations:

**Real source bugs fixed:**
- `Core\Exception\SystemException` and `ConfigurationException` were referenced throughout
  (`Container.php`, `Base.php`, `Http/URI.php`, `Http/Session.php`) but only ever defined inside
  `Core/Exception/PhuseExceptions.php` - a file bundling six exception classes that Phuse's
  namespace-to-filepath autoloader can never actually load (it looks for
  `Core/Exception/SystemException.php`, not a class living inside `PhuseExceptions.php`). Extracted
  both into their own properly-named files matching the autoloader's expectations; deleted
  `PhuseExceptions.php` entirely (its other four classes were exact-name duplicates of already-used
  standalone files, or - `FilesystemException` - referenced nowhere at all).
- `Core\Utilities\Image\ImageTrait::setImageSource()` called `$this->getImageType($imagePath)`,
  a method that was never implemented anywhere - every single `Image` operation (`resize()`,
  `crop()`, `rotate()`, `compress()`, `save()`, etc.) fataled. Implemented it via `getimagesize()` +
  `image_type_to_extension()`.
- `Core\Utilities\Upload\UploadConfig::setAllowedMimes()`'s validation regex rejected the `.`
  character, so the real, IANA-registered MIME type for `.docx` files
  (`application/vnd.openxmlformats-officedocument.wordprocessingml.document`) was rejected as
  "invalid format." Widened the regex to the full RFC 6838 token character set (`!#$&-^_.+`).
- `UploadConfig::setImageDimensions()` unconditionally required all four dimensions to be positive,
  but `forDocuments()` deliberately passes `(0, 0, 0, 0)` as a documented sentinel meaning "skip
  image validation entirely" (documents aren't images). Added a special case allowing that exact
  all-zero combination through.

**Test-only fixes** (source behavior was already correct/intentional):
- `RouterTest` needed `$_SERVER['HTTP_HOST']` set to exercise the subdirectory-access code path
  (unset under CLI, which silently took the domain-access branch instead) - a test environment
  gap, not a Router bug. Also fixed 5 hardcoded expected route keys that had spurious backslash
  escaping and were missing the `/?` optional-trailing-slash `preparePattern()` always includes.
- `StrTest::testGenerateMetaKeywords` asserted that "php" should be excluded from extracted
  keywords with a comment claiming "should be lowercase" that didn't match the assertion at all -
  a copy-paste mistake. `generateMetaKeywords()` has no stop-word filtering by design; "php" is a
  legitimate keyword in a sentence explicitly about "PHP and JavaScript."
- `TemplateTest` used single-brace `{name}` syntax throughout, but Phuse's template engine has
  used double-brace `{{name}}` syntax since v1.2.1 specifically so single braces in inline CSS/JS
  pass through untouched - these tests predate that migration and were never updated. Also fixed:
  `testExceptionMethodRendersErrorTemplate`/`WithCustomTemplate` wrapped `Parser::exception()`
  (typed `: never`, always throws a catchable `Core\Exception\Error` rather than echoing directly)
  in `ob_start()`/`ob_get_clean()`, which both failed the assertion and caused the "did not close
  its own output buffers" risky warnings; rewrote to expect the exception directly. `testClearCache`
  expected `clearCache()` (no force) to return `true`, contradicting its own safe-by-default design
  (`Config\Template::$autoClearInDevelopment` is `false` under the `testing` env). `testDataMerging`
  expected a missing `{{city}}` variable to render as an empty string, but the parser deliberately
  leaves unresolved placeholders intact so missing variables stay visible for debugging.
  `testSecurityWithUnsafeVariableNames` asserted `valid_name` (a perfectly safe identifier) should
  NOT interpolate, contradicting its own test data's `'should work'` value.
- `UploadTest`: `is_uploaded_file()`/`move_uploaded_file()` can only ever succeed for files that
  went through PHP's real HTTP upload handling - fundamentally unfakeable from a CLI test. Added
  namespace-scoped shim functions (PHP resolves unqualified calls from the innermost namespace
  first) so calls made from within `Core\Utilities\Upload` resolve to test-only stand-ins, with
  zero effect on the real global functions used in production. Also fixed a stale `2 MB` size
  expectation for `UploadConfig::forImages()`, whose default has been `5 MB` since v1.2.5.

`phpstan-baseline.neon` regenerated - several of its suppressed entries corresponded to the
`getImageType()`/`DatabaseException` bugs above and are no longer needed now that they're fixed.

### CI — Fixed a False-Failure Exit Code Despite 0 Errors/0 Failures

Even after the full suite above went green, GitHub Actions kept marking the "Run test suite" step
as failed while the PHPUnit summary itself read "OK, but there were issues!" with
`Tests: 238, Assertions: 464, PHPUnit Warnings: 1, PHPUnit Deprecations: 1, Skipped: 1` - zero
actual errors or failures. Root cause: `setup-php` is configured with `coverage: none` (no
Xdebug/PCOV installed on the runner), but `phpunit.xml` still declares a `<coverage>` block with
HTML/Clover `<report>` output. PHPUnit's attempt to honor that report request without a driver
raises a "No code coverage driver available" test-runner warning, and PHPUnit 10.5's
`ShellExitCodeCalculator` exits non-zero whenever that warning fires alongside an attempted
coverage report - confirmed locally: `php vendor/bin/phpunit` exits `1` with that warning present,
but exits `0` with `--no-coverage`, for the exact same 238/238 pass. Fixed by adding
`--no-coverage` to the CI "Run test suite" step (coverage was never actually being collected or
uploaded by this workflow, so nothing is lost).

## v1.2.7 (2026-07-02)

### Core — Router

#### Named Routes

Routes can now be named for reverse URL generation. `add()`/`get()`/`post()`/`put()`/`delete()`
return `static` so registration is chainable:

```php
$router->get('/users/([a-zA-Z0-9\-]+)/edit', 'UsersController', 'edit')->name('users.edit');

$url = $router->route('users.edit', [$userId]);
```

`route(string $name, array $params = []): string` substitutes each positional value into the
route's original capture groups in order, then prefixes the result with the correct base URL for
domain vs. subdirectory access. Throws `\InvalidArgumentException` for an unknown name.

#### Debug Log Spam Removed

`run()` no longer logs a `headers_sent()` check on every single request - it was unconditional
debug output left over from development and provided no operational value while bloating `Logs/`.

#### Route Cache Writes Batched

`add()` previously called `cacheRoutes()` (a full `file_put_contents()`) after every individual
route registration. As of this release, the route array is still updated in memory immediately,
but the cache file itself is only written once per request via a new `flushRouteCache()`, called
from `run()`. Registering 50 routes during a cold cache now performs 1 file write instead of 50.

### Core — Boot

`Core/Boot.php` now loads `App/helpers.php` (if the consuming application defines one) immediately
after the autoloader is registered - a single place to register global helper functions instead of
requiring them ad hoc throughout the app.

### Core — Security

#### `Core\Security\Password` — New

Wraps `password_hash()`/`password_verify()`/`password_needs_rehash()` with Argon2id as the default
algorithm (falling back to bcrypt when the Argon2id extension isn't available):

```php
$hash = Password::hash($plain);
Password::verify($plain, $hash);
Password::needsRehash($hash);
```

A matching `password` validator rule was added to `Core\Utilities\Validator\ValidatorTrait` for
basic length checks (`$validator->rule('password', 'password', 12)`).

### Documentation

Four new guides fill previously-undocumented gaps: [docs/router.md](docs/router.md),
[docs/middleware.md](docs/middleware.md), [docs/security.md](docs/security.md), and
[docs/encryption.md](docs/encryption.md) - including the `Client::setTrustedProxies()`
IP-spoofing fix (shipped in v1.2.5) and the `Encryption` class, both of which previously had no
documentation at all.

## v1.2.6 (2026-07-01)

### CSS Framework

#### Icon System Split (`icons.css`)

The `.pi` / `.pi-*` icon rules (base class, size modifiers, and every icon definition) moved out of `styles.css` into a dedicated `Public/assets/css/icons.css`. `styles.css` now pulls it in with `@import url("icons.css")` at the same location the section used to live, so no consuming project or view needs to change how it loads CSS - every existing `<link href="styles.css">` tag keeps working unchanged.

#### New Icons

25 new icons added, growing the library past 100 icons:

| Class | Description |
| --- | --- |
| `.pi-clipboard` | Clipboard - forms & submissions |
| `.pi-spinner` | Loading spinner |
| `.pi-circle` | Generic hollow circle / fallback icon |
| `.pi-map` | Full map view |
| `.pi-verified` | Verified badge |
| `.pi-shopping-cart` | Shopping cart |
| `.pi-print` | Printer |
| `.pi-play-circle` | Video play button |
| `.pi-minus-circle` | Remove / negative status |
| `.pi-key` | Security / 2FA |
| `.pi-puzzle` | Plugin / module |
| `.pi-package` | Package / bundle |
| `.pi-languages` | i18n / translate |
| `.pi-send` | Send action |
| `.pi-log-in` | Sign in |
| `.pi-log-out` | Sign out |
| `.pi-help-circle` | Help / support |
| `.pi-rss` | RSS feed |
| `.pi-share-2` | Social share |
| `.pi-thumbs-up` | Like / engagement |
| `.pi-flag` | Flag / report |
| `.pi-server` | Server |
| `.pi-cloud` | Cloud |
| `.pi-wrench` | Tools / settings |
| `.pi-building` | Organization |

#### Icon Showcase Sync

`examples/icons` was out of sync with the actual icon inventory - 15 icons added in v1.2.4/v1.2.5 (`archive`, `bars`, `briefcase`, `chart-bar`, `cog`, `history`, `images`, `inbox`, `message`, `mobile`, `monitor`, `palette`, `pencil`, `sparkle`, `video`) were never added to the showcase grid. All 15 are now shown, plus new grids for the v1.2.6 additions above.

## v1.2.5 (2026-06-26)

### Core — Controller Helpers

Four convenience methods added to `Core\Controller` so subclasses no longer need to reach into sub-objects for common actions:

- **`redirect(string $url)`** — delegates to `$this->uri->redirect()` (includes open-redirect protection); declared `never`
- **`json(array $data, int $status = 200)`** — calls `Response::json()` and terminates; declared `never`
- **`isAjax(): bool`** — reads `HTTP_X_REQUESTED_WITH` header via `$this->input->isAjax()`
- **`flash(string $type, string $message)`** — stores `['type', 'message']` in the session flash key for one-request notifications

### Core — HTTP

#### `Response::json()` - Static JSON Terminator

New `Response::json(array $data, int $status = 200): never` sets `Content-Type: application/json`, `http_response_code`, echoes `json_encode($data)`, and calls `exit`. Avoids boilerplate in every API action.

#### `Input::isAjax()`

New method checks `strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'`.

#### `Client::getIpAddress()` — IP Spoofing Fix

`getIpAddress()` previously iterated all proxy forwarding headers (`X-Forwarded-For`, `CF-Connecting-IP`, etc.) and returned the first valid public IP — allowing any client to spoof its IP by setting a forged header. Fixed:

- New `static $trustedProxies = []` — empty by default; call `Client::setTrustedProxies(array $ips)` during bootstrap to register upstream proxy addresses
- Forwarding headers are only inspected when `REMOTE_ADDR` is in `$trustedProxies`
- Falls back unconditionally to `REMOTE_ADDR` otherwise

### Core — Database

#### `Connection::execute()` — Type-Safe PDO Binding

`execute()` previously merged `$this->boundParams` with any caller-passed params and passed them all to `PDOStatement::execute($array)` — PDO treats every value in the array as `PARAM_STR`, silently coercing `null`, booleans, and integers to strings.

Fixed: when params were already bound type-correctly via `arrayBind() → bindValue()`, `execute()` now calls `$statement->execute()` with no arguments, preserving the correct PDO types. Explicit params passed by the caller (e.g. from inline queries) still use `execute($params)` as before.

### Core — Router

Three fixes:

- **FQCN module support** — if the controller string already begins with `App\`, it is used as-is (no namespace prepend). Module controllers registered as `App\Modules\Blog\Controllers\Admin\PostsController` now resolve correctly
- **Route capture type** — matches are cast to `string` via `array_map('strval', $matches)` before dispatch, so UUID captures (which are strings, not ints) arrive correctly typed
- **`is_dir()` guard** — cache directory existence is now checked with `is_dir()` instead of `file_exists()`, which could return true for a stale file at the same path

### Core — Log

`Log::write()` previously called `mkdir()` only after `file_exists($logFile)` returned false — which also returned false when the path pointed to a file (not a directory). Fixed to check `is_dir(Path::LOGS)` before creating the directory.

### Core — Template Parser

#### `findTopLevelElse()` — New Helper

New `protected function findTopLevelElse(string $blockContent): int|false` scans a full `{% if %}...{% endif %}` block and returns the position of the **top-level** `{% else %}` — skipping any `{% else %}` that belongs to a nested `{% if %}`. Previously, `strpos()` was used which would match the first `{% else %}` regardless of nesting depth, corrupting the output of `{% if %}{% if %}{% else %}{% endif %}{% else %}{% endif %}` patterns.

#### `findTopLevelIfBlocks()` — Off-by-one + Else Fix

- `{% endif %}` token is 11 characters, not 12 — offset and substring length corrected throughout
- `{% else %}` boundary now found via `findTopLevelElse()` instead of `strpos()`
- `$elseEnd` computed as `strlen($blockContent) - 11` (the outer `{% endif %}` is always the last token), eliminating the nested `strpos()` that returned the first inner `{% endif %}`

#### Condition Regex Fix

Trailing space removed from the identifier character class in `preg_replace_callback`: was `[a-zA-Z0-9_.|\'\": ]` (space inside brackets could match whitespace), now `[a-zA-Z0-9_.|\'\":]`.

### Core — Upload

`UploadConfig::imageProfile()` preset max size raised from 2 MB to 5 MB to better suit CMS image uploads.

### CSS Framework

#### New Icons (`.pi` system)

Six new icons added:

| Class | Description |
| --- | --- |
| `.pi-bars` | Hamburger / menu icon |
| `.pi-chart-bar` | Bar chart icon |
| `.pi-video` | Video camera icon |
| `.pi-images` | Multiple images / gallery icon |
| `.pi-inbox` | Inbox / tray icon |
| `.pi-cog` | Settings / cog icon |

#### `.vtx-loading` Utility

New `.vtx-loading` class: `opacity: 0.45; pointer-events: none; transition: opacity .12s ease` — use on any element while an async operation is pending.

#### Date / Time Input Styling

Consistent styling for `input[type=date]`, `input[type=datetime-local]`, `input[type=time]`, `input[type=month]`, and `input[type=week]` inside `.form-control`:

- `color-scheme: light` (explicit, prevents OS mismatch)
- Webkit calendar picker indicator: `opacity: 0.5`, pointer cursor, hover to `0.85`
- Dark theme via `[data-theme=dark]` and `prefers-color-scheme: dark` media query: `color-scheme: dark`

---

## v1.2.4 (2026-06-22)

### Database Builder — SQL Injection Security Fixes

Backported security patches from the Vertext CMS database layer to the Phuse query builder.

#### `quoteIdentifier()` — Safe Identifier Quoting

Added a protected `quoteIdentifier(string $field): string` helper to `BuildersTrait`. It sanitizes column and table names by stripping any character that is not `[a-zA-Z0-9_]` and wrapping each part in database-appropriate quote characters:

- **MySQL** (default, backtick): `` `column_name` ``
- **PostgreSQL** (overridden in `PgSQL`): `"column_name"`

Table-qualified identifiers (e.g. `posts.title`) are split on `.` and each segment is quoted individually.

#### `bindValue()` — Parameterized Value Binding

Added a private `bindValue(mixed $value): string` helper to `BuildersTrait`. It registers a value in `$this->binds` under a unique `:qb_N` placeholder and returns the placeholder, ensuring all values flow through PDO prepared-statement binding rather than string interpolation.

#### Methods Fixed — Identifier Injection + Value Injection

All of the following methods previously accepted raw field names and/or values by concatenating them directly into the SQL string. They now call `quoteIdentifier()` for the field argument and `bindValue()` for every value argument:

**`BuildersTrait` (shared baseline):**
`month()`, `year()`, `day()`, `whereJsonContains()`, `dateFormat()`, `jsonExtract()`, `jsonContains()`, `caseWhen()`, `regexp()`, `fullTextSearch()`, `stringAgg()` (separator sanitized via `preg_replace`)

**`MySQL` driver (overrides):**
`dateFormat()`, `fullTextSearch()`, `jsonExtract()`, `jsonContains()`, `groupConcat()` (separator sanitized), `ifNull()`, `caseWhen()`, `regexp()`

**`PgSQL` driver (overrides):**
`quoteIdentifier()` — overrides trait default to use double-quote style;
`insertIgnore()` — overrides trait to emit `ON CONFLICT DO NOTHING` instead of MySQL-only `INSERT IGNORE`;
`dateFormat()`, `fullTextSearch()`, `jsonExtract()` (path sanitized), `jsonExtractPath()` (path parts sanitized), `jsonContains()` (path sanitized), `stringAgg()` (separator sanitized), `coalesce()`, `caseWhen()`, `regexp()`, `arrayContains()`, `ilike()`

#### `orderBy()` — Multi-Column Support

`BuildersTrait::orderBy()` now accumulates clauses instead of overwriting: calling `->orderBy('name', 'ASC')->orderBy('created_at', 'DESC')` produces `ORDER BY name ASC, created_at DESC`.

### ORM / Model

#### `get()` — Single-Record Detection Fix

The `limit == 1` branch previously checked `isset($result['id'])` to detect a single associative row — this broke any table whose primary key was not literally named `id`. The guard is now `empty($result) || !is_array(reset($result))`, which correctly detects any flat associative array regardless of its key names. The same fix is applied to the cache-hit path inside `executeGet()`.

#### `Model::on()` — Shared-Connection Factory

New static factory method `Model::on(Connection $conn, string $table, string $database = 'default'): self` creates a Model instance that reuses an existing `Connection` instead of acquiring one from the pool. Use this to run multiple queries on the same handle inside a transaction:

```php
$conn = $orderModel->db;
$lineModel = Model::on($conn, 'order_lines');
```

The injected connection is never returned to the pool when the instance is destroyed — the original owner remains responsible for it.

#### `withoutTimestamps()`

New fluent method that disables automatic `created_at` / `updated_at` stamping for the current query. Useful for tables that do not have timestamp columns or use non-standard names.

#### `whereRaw()` — Parameterized Raw Conditions

New `whereRaw(string $sql, array $binds = []): self` method for raw WHERE fragments that require explicit bind values — e.g. parenthesised OR groups that `where()` / `orWhere()` cannot express:

```php
->whereRaw('(title ILIKE :s1 OR body ILIKE :s2)', [':s1' => '%foo%', ':s2' => '%foo%'])
```

#### `distinct()` — Deferred Flag

`distinct()` now sets a private `$isDistinct` flag instead of calling `builder->distinct()` immediately. The flag is consumed in `executeGet()` by prepending `DISTINCT` to the SELECT fields string, which avoids double-DISTINCT issues when `select()` is called after `distinct()`.

#### `select()` — Stores Fields

`select()` now stores the resolved field string in `$this->fields` before passing it to the builder, so `executeGet()` picks up the correct column list when DISTINCT is active.

#### `orderBy()` — Default Direction

`Model::orderBy()` now defaults `$order` to `'DESC'` so `->orderBy('created_at')` works without a second argument.

#### `clearQueryCache()` on Write Operations

All three write paths (`save()`, `update()`, `delete()`) now call the new private `clearQueryCache()` helper immediately after a successful execute, ensuring stale SELECT cache entries are invalidated after any data change.

### CSS — New Icons + Dark Mode Refinement

#### New Icons (`.pi` system)

Four new icons added to the CSS icon system:

| Class | Description |
| --- | --- |
| `.pi-pencil` | Edit / pencil icon |
| `.pi-archive` | Archive box icon |
| `.pi-message` | Chat / message bubble |
| `.pi-sparkle` | Sparkle / AI indicator |

#### Dark Mode Palette Refresh

Dark mode CSS variables (`[data-theme=dark]` and the `prefers-color-scheme: dark` media query fallback) updated to a darker, less blue-shifted palette for improved visual comfort:

- Background levels: `#0F172A` / `#1E293B` / `#334155` → `#14171e` / `#191c26` / `#1f2330`
- Text: `#F1F5F9` / `#94A3B8` / `#64748B` → `#dce2f0` / `#8b93ac` / `#525c74`
- Borders: `#334155` / `#475569` → `#22273a` / `#2d3347`
- Primary light: `#1E3A8A` → `#162050`

---

## v1.2.3 (2026-05-24)

### JavaScript Components - Complete Overhaul

Full rewrite of `Public/assets/js/scripts.js`. All components are now **static methods** on the `Phuse` class (not constructors) and use a shared **WeakMap state store** to persist data across multiple handler calls on the same element.

#### WeakMap State Store

```js
static _store = new WeakMap();
static _get(el)       { return this._store.get(el) || {}; }
static _set(el, data) { this._store.set(el, { ...this._get(el), ...data }); }
```

Prevents stale closure data and carousel index resets on every click.

#### Carousel

- Persistent slide index stored per element via WeakMap - clicking prev/next no longer resets to slide 0
- `goTo(index)`, `next()`, `prev()` API
- Indicator dots stay in sync with active slide
- Carousel arrow icons added to CSS (SVG `background-image` on `.carousel-control-prev-icon` / `.carousel-control-next-icon`)

#### Offcanvas

- Dynamic `#phuse-offcanvas-backdrop` created on `show()`, removed on `hide()`
- Fade-in/out via `opacity` transition
- Body scroll locked (`overflow: hidden`) while open
- `data-toggle="offcanvas"` + `data-target="#id"` on trigger; `data-dismiss="offcanvas"` on close button

#### Popover

- `e.stopPropagation()` prevents the document listener from closing the popover immediately on open
- `data-popover-open` attribute tracks open state
- Closes on outside click via document listener
- Positioned below trigger with off-screen width measurement

#### Tooltip

- Fixed event delegation: `mouseenter`/`mouseleave` do not bubble - switched to `mouseover`/`mouseout`
- **Color variants**: reads trigger button's class (`btn-danger`, `btn-success`, etc.) and applies `tooltip-{variant}` class - matching CSS variants set the tooltip background color
- `data-placement` attribute (top/bottom/left/right)
- Saves/restores native `title` attribute to suppress browser native tooltip

#### Toast

- Fixed top-right `#phuse-toast-container` (`position:fixed; top:1rem; right:1rem; z-index:9999`)
- Four types: `success`, `error`, `warning`, `info` - all with white text and pi icon in header
- Slide-in animation (`translateX(110%)` → `translateX(0)`)
- Auto-dismiss after 4 seconds; `×` close button removes toast immediately
- `Phuse.toast(message, type, duration)` static API

#### Accordion

- Correct DOM traversal: `button.closest('.accordion-item').querySelector('.accordion-body')`
- `collapsed` class controls arrow rotation and header color via CSS
- `open()` restores inline padding before animating `max-height`; `close()` zeros padding alongside `max-height` to prevent border-box bleed-through
- CSS: `.accordion-body` gets `overflow: hidden; transition: max-height .3s ease`
- Initially-collapsed bodies require `style="max-height:0;padding-top:0;padding-bottom:0;overflow:hidden;"`

#### Modal (new - full implementation)

Previously a bare show/hide. Now a complete implementation:

- Dynamic `#phuse-modal-backdrop` with `.fade` → `.show` opacity transition
- Body scroll locked while open
- **Click-outside close**: click on `.modal` overlay (not `.modal-dialog`) hides the modal
- **Escape key**: `keydown` listener attached on `show()`, removed on `hide()`
- **Static backdrop**: `data-backdrop="static"` disables both click-outside and Escape key
- Three modal sizes via class on `.modal`: default (560 px), `.modal-lg` (800 px), `.modal-xl` (1140 px), `.modal-sm` (300 px)
- Backdrop element removed from DOM after closing animation

```html
<!-- Basic -->
<div class="modal fade" id="my-modal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Title</h5>
        <button class="btn-close" data-dismiss="modal"><i class="pi pi-x"></i></button>
      </div>
      <div class="modal-body">Content here.</div>
      <div class="modal-footer">
        <button class="btn btn-secondary" data-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Confirm</button>
      </div>
    </div>
  </div>
</div>

<!-- Static backdrop (no Esc / click-outside) -->
<div class="modal fade" data-backdrop="static" ...>...</div>
```

#### Tabs

- Removed deprecated global `event` object - `show(targetId, triggerEl)` now receives the trigger element directly from the click handler

#### ScrollSpy

- Removed erroneous `new` keyword - `Phuse.scrollSpy(el)` is a static method, not a constructor
- Listens on the scrollable element itself (not `window`)
- Queries nav links from `data-target` nav element

### CSS Fixes

- **Carousel arrows**: Added SVG `background-image` to `.carousel-control-prev-icon` and `.carousel-control-next-icon`
- **Accordion body**: Added `overflow: hidden; transition: max-height .3s ease` to `.accordion-body`
- **Tooltip variants**: New CSS rules `.tooltip-primary`, `.tooltip-success`, `.tooltip-danger`, `.tooltip-warning`, `.tooltip-info` - each sets `.tooltip-inner { background-color: … }`
- **Global `.btn-close`**: Replaced scoped `.alert .btn-close` with a global rule (`display:inline-flex`, `width/height:1.75rem`, `border-radius`, hover background); scoped rule retained only for `position:absolute` in alerts. All `btn-close` buttons now contain `<i class="pi pi-x"></i>`
- **Toast info text**: Changed info toast text from `#000` to `#fff`

### Template Parser Fixes

- **`parseRawOutput()`**: Returns the original match when resolved value is `null`, array, or object - prevents `Array to string conversion` warning
- **`parseNestedProperties()`**: Same guard before `(string)` cast
- **`resolveExpressionValue()`**: Returns empty string when value is array or object

### New Assets

- `Public/assets/images/headphones.svg` - flat SVG headphone illustration for product page placeholder
- Asset version query strings (`?v=…`) added to all view files for reliable cache-busting

### Components Page (`/examples/components`)

Complete rewrite of `App/Views/examples/components.php`:

- Ten sections: Alert, Button, Carousel, Modal, Offcanvas, Popover, Tooltip, ScrollSpy, Toast, Accordion
- Pi icons on all section headings
- `<pre class="code-block">` snippets for every component
- All `btn-close` elements use `<i class="pi pi-x"></i>`
- Proper escaped HTML in code snippets (no template substitution inside `<pre>`)

### Emoji Removal

All remaining emoji characters removed from view files and controllers; replaced with `<i class="pi pi-…">` icon elements.

---

## v1.2.2 (2026-02-24)

### CSS Framework - Flat/Modern Rewrite + Icon System

Complete overhaul of `Public/assets/css/styles.css` with a flat, professional, light-first design system.

#### Design System

- **Design tokens**: All CSS custom properties use the `--ps-` prefix (Phuse System). Light-first with full dark mode via `[data-theme=dark]` attribute.
- **Color palette**: Primary `#2563EB`, Success `#16A34A`, Danger `#DC2626`, Warning `#D97706`, Info `#0891B2`
- **Flat aesthetic**: No gradients, minimal shadows, clean 1px borders, `border-radius: 6px`, system font stack

#### Icon System (`.pi`)

New CSS-based hollow SVG icon system - no icon fonts, no external files, no extra HTTP requests.

**50+ icons** covering: navigation, users, files, status, dev tools, time & location.

```html
<!-- Two-class pattern: base + icon name -->
<i class="pi pi-home"></i>
<i class="pi pi-check text-success"></i>
<i class="pi pi-download me-1"></i>Download

<!-- Size utilities -->
<i class="pi pi-star pi-2x"></i>   <!-- 2rem -->
<i class="pi pi-star pi-lg"></i>   <!-- 1.25rem -->
```

**How it works**: Each `.pi-name` class applies a URL-encoded inline SVG via `mask-image`. The `background-color: currentColor` provides the actual rendered color, so icons inherit their color from the surrounding text.

Available sizes: `pi-xs`, `pi-sm`, `pi-lg`, `pi-xl`, `pi-2x`, `pi-3x`, `pi-4x`

#### Template Engine - `protectHtmlBlocks` Removed

- Removed `protectHtmlBlocks()` / `restoreHtmlBlocks()` from `parseTemplate()` pipeline - no longer needed since double-brace `{{}}` syntax never conflicts with CSS/JS single `{}`.
- This eliminates the `___PROTECTED_CODE_0___` placeholder bug caused by nested `<code>` inside `<pre>` blocks.
- Parser pipeline simplified from 12 steps to 8 steps.
- **`parseForeach()` fix**: Added `parseRawOutput()` call inside loop iterations so `{!! var !!}` works correctly inside `{% foreach %}` blocks.

#### New Example: Icon System

- Added `App/Views/examples/icons.php` - live demonstration of all icons, sizes, colors, and button usage
- Accessible at `/examples/icons`

#### Inline Assets Example Fix

- `App/Views/examples/inline_assets.php` - all template syntax shown as code examples now correctly uses HTML entities (`&#123;&#123;var&#125;&#125;`) to prevent parser substitution.
- Added `userName` to `inlineAssets()` controller data for live demo completeness.

### Tests

- All 44 existing tests continue to pass (no breaking changes to parser API)

---

## v1.2.1 (2026-05-22)

### Core/Template - Double-Brace Syntax Overhaul

**Breaking change**: Variable placeholders changed from single `{variable}` to double `{{variable}}`, matching the syntax used by **Twig** and **Laravel Blade**. Control-flow tags (`{% if %}`, `{% foreach %}`, `{% for %}`) are unchanged.

#### Why

Single curly braces conflicted with inline CSS (`.class { color: red; }`) and inline JavaScript (`var obj = { key: val };`), corrupting templates that contained styles or scripts. Double braces eliminate all conflicts - only `{{ }}` triggers parsing.

#### New variable syntax

- **`{{variable}}`** - scalar variable output (replaces `{variable}`)
- **`{{user.profile.age}}`** - dot-notation nested access (replaces `{user.profile.age}`)
- **`{{name|upper}}`** - filter (replaces `{name|upper}`)
- **`{{name|substr:0:1|upper}}`** - chained filters with params (unchanged behaviour, new delimiter)

#### New v1.2.1 syntax additions

- **`{!! variable !!}`** - Raw / unescaped HTML output (Laravel Blade parity). Use for trusted rich-text content only.
- **`{# comment #}`** - Template comments stripped entirely from output (Twig parity). Supports multi-line.
- **`@{{variable}}`** - Escaped output tag - renders as the literal text `{{variable}}` without substitution (Blade `@{{ }}` parity).

#### Parser pipeline improvements

- `parseComments()` - strips `{# … #}` blocks before any other processing
- `parseRawOutput()` - resolves `{!! var !!}` expressions
- `parseEscapedSyntax()` / `restoreEscapedSyntax()` - protects `@{{…}}` blocks so they survive the full pipeline
- `parseArray()` - block-style array loop updated to `{{var}}…{{/var}}` delimiter; removed the old `str_replace(['{','}'],'',…)` hack that could corrupt CSS/JS inside loop bodies
- `restoreHtmlBlocks()` - updated to resolve `{{key}}` (was `{key}`) in `<script>` blocks on restore
- `parseForeach()` / `processNestedForeach()` - loop variable replacements now use `{{loopVar}}` keys
- `parseFor()` - numeric loop replacement updated to `{{i}}`
- All filter and nested-property regexes updated to match `{{…}}` double-brace delimiters

#### Inline CSS & JavaScript safety (the core fix)

```html
<style>
  /* ✅ CSS rules with { } are 100% safe - never parsed */
  .btn { color: red; border-radius: 0.25rem; }
  .hero { background: {{bgColor}}; }   /* dynamic value still works */
</style>

<script>
  // ✅ JS objects and control flow are completely safe
  var cfg = { debug: false };
  if (cfg.debug) { console.log("ok"); }

  // ✅ Inject PHP values with {{variable}}
  var apiUrl = "{{apiUrl}}";
</script>
```

#### Migration from v1.2.0

| Old | New |
| --- | --- |
| `{variable}` | `{{variable}}` |
| `{user.name}` | `{{user.name}}` |
| `{name\|upper}` | `{{name\|upper}}` |
| `{items}…{/items}` | `{{items}}…{{/items}}` |
| `{% if %}` | unchanged |
| `{% foreach %}` | unchanged |

### New example: Inline CSS & JS Safety

- Added `App/Views/examples/inline_assets.php` - live demonstration of single-brace CSS/JS safety, new syntax features, and dynamic value injection into style attributes and script blocks
- Accessible at `/examples/inline-assets`

### Documentation

- `docs/template-system.md` fully rewritten for v1.2.1 syntax with Twig/Blade comparison table, migration guide, inline CSS/JS safety section, and troubleshooting

### Test Suite

- `tests/Core/TemplateTest.php` updated - all template strings use `{{variable}}` syntax
- New test cases: inline CSS preservation, inline JS preservation, JS variable injection inside `<script>` tags, `{# comment #}` stripping, `{!! raw !!}` output, `@{{escaped}}` literal output, filter chaining, numeric for loop

---

## v1.2.0a (2026-05-18)

### Core/Http/Request.php

- **`extractResponseCode()` Scope Fix**: `$http_response_header` is a PHP local variable set only in the scope where `fopen()` runs - it was never accessible inside `extractResponseCode()`, causing it to always return the fallback `200`. The headers array is now passed as a parameter from the calling scope. This was the root cause of all HTTP response code detection being broken (401 checks, token refresh triggering, CMS token expiry detection)
- **`refreshRequest()` - `json_decode` fix**: Session token (`sesstoken`) is stored as a JSON string; the method was accessing it as an object without decoding first, causing property lookups to always fail and the refresh to throw before even attempting
- **`refreshRequest()` - refresh body fix**: The refresh endpoint receives the full token JSON (matching `Token.php`), not just `{"refresh_token":"..."}` - only `access_token` presence is now required before attempting the call
- **`updateSessionWithNewToken()` - session storage fix**: New token is now stored as `json_encode()`d string; previously stored as a raw PHP object, which broke subsequent JSON decoding of the session token

### Core/Http/URI.php

- **`redirect()` relative path support**: Method no longer rejects non-absolute URLs - relative paths are resolved to absolute URLs using the current scheme and host before validation, allowing controller redirects like `redirect('/admin/login')` to work correctly
- **`redirect()` loopback allowance**: Added explicit `$isLoopback` check so redirects to `127.*` / `::1` addresses are permitted (previously blocked by the private IP filter)

### Core/Template/ParserTrait.php

- **`restoreHtmlBlocks()` script variable substitution**: Protected `<script>` blocks are now processed for template variable substitution on restore - variables like `{adminUrl}`, `{apiUrl}` inside `<script>` tags now resolve correctly instead of being left as literal placeholders

---

## v1.2.0 (2026-05-15)

### Database Layer

- **Critical Query Parameter Fix**: Rewrote parameter binding in `BuildersTrait` to use unique placeholder names (`param_N`, `where_N`) - eliminates bind conflicts when the same column appears in multiple clauses or queries
- **`!=` Operator Support**: Added `!=` to the comparison operators list in query builders
- **PostgreSQL Driver Overhaul**: `PgSQL` now has its own `compile()` and `resetQuery()` implementations; `resetQuery()` also clears the binds array to prevent cross-query parameter leakage
- **Connection Tracking**: `Connection` now tracks bound parameters internally via `$boundParams`; `arrayBind()` correctly handles colon-prefixed parameter keys; `execute()` merges tracked and passed params
- **UUID Primary Key Support**: `save()` return type widened to `int|string|bool`; PostgreSQL `RETURNING` clause properly fetches string UUIDs without casting to int
- **Double-Execution Fix**: `Connection::single()` no longer re-executes a statement that already ran (fixes INSERT + RETURNING flow)
- **Build Safety**: `Model::build()` now ensures the `FROM` clause is always set before `compile()` is called
- **Bind Lifecycle Fix**: `save()` and `build()` capture binds before `compile()` resets them; `resetBoundParams()` is called after each query to prevent accumulation
- **`whereNull` / `whereNotNull` Fix**: Both now call `whereQuery()` instead of `where()` to avoid unintended parameter binding

### ORM / Model (v1.2.0)

- **Audit Fields**: Added `created_by`, `updated_by`, `deleted_by` column support with configurable nullable column properties (`createdByColumn`, `updatedByColumn`, `deletedByColumn`)
- **`setCurrentUser()` / `getCurrentUser()`**: New methods to set the current user ID for automatic audit trail population on insert and update
- **`primaryKey` Visibility**: Changed from `public` to `protected` to prevent accidental external mutation
- **Nullable Timestamp Columns**: `createdAtColumn`, `updatedAtColumn`, `deletedAtColumn` are now nullable - set to `null` to disable individual timestamp fields
- **`where()` Smart Detection**: Operator/value swap now only triggers when the second argument is an actual SQL operator string, preventing false positives with UUID values
- **Debug Properties**: Added `lastDebugQuery` and `lastDebugBinds` public properties for error reporting without echoing to output
- **Detailed Error Logging**: PDOException code, message, file, and line are now logged on save/query failure; update errors include the SQL and bound params

### Template System

- **Filter Chaining**: Filters can now be chained with `|` - e.g. `{name|substr:0:1|upper}`
- **Parameterized Filters**: Filters now accept colon-delimited parameters with quoted string support - e.g. `{date|date:'M d, Y'}`
- **New `substr` Filter**: `{variable|substr:start:length}` for substring extraction
- **New `date` Filter**: `{variable|date:'Y-m-d'}` supporting both Unix timestamps and date strings
- **Nested `{% if %}` Block Support**: Replaced regex-based if parsing with a proper nesting-aware parser (`parseNestedIfBlocks` / `findTopLevelIfBlocks`) - nested conditionals no longer break the outer block
- **`{% else %}` in Loop Conditionals**: `{% if %}...{% else %}...{% endif %}` blocks inside `{% foreach %}` loops now correctly render the else branch
- **Filter Order Fix**: Filters are now parsed after `{% foreach %}` processing using `$this->data`, ensuring loop variables are available to filters
- **Filters Inside Loops**: Filters are now also applied to content inside foreach loop iterations
- **Condition Filter Support**: Condition evaluation now resolves `variable|count` expressions and handles arrays (non-empty = `true`) and objects in conditions

### Utilities

- **`Str` Formatting Methods**: Added seven new static methods to `Core\Utilities\Text\Str`:
  - `formatBytes(int $bytes, int $precision)` - human-readable file sizes (B/KB/MB/GB/TB)
  - `formatNumber($number, int $decimals)` - thousands-separated number formatting
  - `formatCurrency($amount, string $currency, int $decimals)` - currency with symbol
  - `formatPercentage($value, int $decimals)` - percentage formatting
  - `formatDatetime($datetime, string $format)` - flexible datetime formatting
  - `slug(string $text)` - URL-safe slug generation
  - `formatPhone(string $phone, string $format)` - configurable phone number formatting

### Core / Config

- **Lazy URI Loading**: `Config` no longer instantiates `URI` in the constructor; it is created on demand via `getURI()` - prevents HTTP context errors during CLI or early bootstrap
- **Config Validation**: Added check that the config file returns an array; throws a clear exception if not
- **PHP Compatibility**: Removed `readonly` from `Config` properties for PHP 8.2/8.3 cross-version compatibility

### Session

- **Idempotent Initialization**: `Session` constructor and `ensureSessionStarted()` now check `session_status()` before calling `session_start()` - eliminates "session already active" warnings in environments that start sessions early
- **Fallback Save Path**: When the configured session save path is missing or not writable, the session falls back to a writable subdirectory under `sys_get_temp_dir()`

### Cache

- **Named Cache Directories**: `FileCache` now accepts a `cacheType` constructor argument passed from `CacheManager`, so each named cache (`query`, `templates`, etc.) writes to its own subdirectory
- **`CacheConfig` Key Fix**: Corrected subdirectory key `'template'` → `'templates'` to match the rest of the framework
- **`FileCache::clear()` Fix**: Fixed inverted deletion condition and switched to `DIRECTORY_SEPARATOR` for cross-platform path correctness; deleted file count is now accurate

### HTTP

- **`Input::post()` Array Fix**: When a POST value is itself an array, `post()` now calls `sanitizeArray()` instead of `sanitize()`, preventing a type error on multi-value fields (e.g. checkboxes)

---

## v1.1.6 (2026-03-11)

- **Cross-Platform Routing Compatibility**: Enhanced routing system to support both domain-based and subdirectory-based access patterns
  - **Dynamic URL Generation**: Automatic detection of access type (domain vs localhost/subdirectory)
  - **Windows/Linux Compatibility**: Proper handling of directory separators across different operating systems
  - **Asset URL Generation**: Correct asset path generation for both access methods
  - **Template Variable Consistency**: Unified baseUrl and assetsUrl handling across controllers
  - **Router Pattern Matching**: Fixed regex patterns to work with both access types
  - **URL Separator Constants**: Added URL_SEPARATOR constant for consistent URL handling
  - **Development Environment**: Seamless switching between local development and production deployments
  - **Backward Compatibility**: All existing localhost/subdirectory installations continue to work
  - **Performance**: Optimized URL generation with minimal overhead
  - **Documentation**: Updated routing documentation with cross-platform examples

## v1.1.5 (2025-11-19)

- **Core Http URI**: Updated core URI handling for local development
- **Core Parser**: Enhanced parsing tag for `<script>` elements
- **Theme Variable Integration**: Integrated all Bootstrap 5.3.8 CSS variables with Phuse-specific `--ps-` prefix
  - **Automatic Theme Switching**: Support for `data-theme="dark"` and `datas-theme="light"` attributes
  - **Dark Theme variables**: Complete dark theme variable set with optimized colors
  - **Light Theme Variables**: Complete light theme variable set with optimized colors
  - **Semantic Color System**: Full semantic color palette (primary, secondary, success, info, warning, danger)
  - **Component Compatibility**: All existing Phuse components now support Bootstrap theme switching
  - **Performance Optimized**: CSS variables for efficient runtime theme customization
  - **Documentation Updated**: Complete CSS framework documentation with theme system integration examples
- **Theme Switching Documentation**: Comprehensive documentation for Bootstrap theme system integration
  - **Theme Switching Examples**: HTML and JavaScript examples for dynamic theme switching

## v1.1.4 (2025-11-17)

- **Complete Bootstrap JavaScript Components Integration**: Full Bootstrap 5.3.8 JavaScript compatibility with Phuse-specific implementations
  - **Alert Component**: Dismissible alert notifications with fade animations and auto-cleanup
    - Supports all Bootstrap alert types (primary, success, warning, danger, info)
    - Click-to-dismiss functionality with smooth animations
    - Automatic alert element removal for memory efficiency
  - **Button Toggle Component**: Interactive button states with checkbox/radio synchronization
    - Active/inactive state toggling via data attributes
    - Form input synchronization for proper form handling
    - Bootstrap-compatible button groups and toolbars
  - **Carousel Component**: Image/media slider with full Bootstrap 5 features
    - Slide navigation with next/previous controls
    - Indicator dots for direct slide access
    - Automatic slide transitions and smooth animations
    - Keyboard navigation and touch support foundation
  - **Offcanvas Component**: Sliding sidebar panels with multiple positioning options
    - Flexible positioning (top, bottom, left, right)
    - Backdrop overlay with click-outside-to-close
    - Smooth slide animations and mobile-optimized sizing
    - Accessibility features with proper ARIA attributes
  - **Popover Component**: Rich content overlays triggered by clicks
    - Customizable title and content via data attributes
    - Smart positioning with viewport awareness
    - Click-outside-to-hide functionality
    - Fade animations with proper cleanup
  - **ScrollSpy Component**: Navigation highlighting based on scroll position
    - Automatic active link updates during scrolling
    - Configurable scroll offset for precision targeting
    - Smooth navigation integration with hash links
    - Performance-optimized scroll event handling
  - **Tooltip Component**: Hover-activated information displays
    - Multiple placement options (top, bottom, left, right)
    - Automatic positioning with collision detection
    - Lightweight implementation without external dependencies
    - Accessible tooltip experience with proper ARIA labels
- **Enhanced Modal System**: Improved modal functionality with better UX
  - Enhanced focus management and accessibility
  - Better backdrop handling and body scroll prevention
  - Improved modal stacking and z-index management
  - Cross-browser compatibility improvements
- **Complete Event Delegation System**: All components use Phuse's optimized event delegation
  - Efficient event binding with automatic cleanup
  - Dynamic component initialization
  - Memory leak prevention through proper event management
  - Performance-optimized selector matching
- **CSS Framework Enhancements**: Supporting styles for new JavaScript components
  - Complete carousel styles with controls and indicators
  - Offcanvas positioning with backdrop support
  - Tooltip and popover positioning with arrows
  - Enhanced alert animations and button states
  - ScrollSpy active state management
  - Dark theme optimizations for all new components
- **Interactive Components Demo**: Complete example page showcasing all features
  - Live component demonstrations at `/examples/components`
  - Code examples with syntax highlighting
  - Real-world usage patterns and best practices
  - Responsive design with mobile optimization
  - Performance monitoring and loading states
- **Framework Integration**: Zero-configuration component initialization
  - Auto-initialization on DOM ready
  - Data attribute-driven configuration
  - No external JavaScript dependencies beyond Phuse core
  - Backward compatibility with existing projects
  - Production-ready component implementations
- **Bootstrap 5.3.8 Full Compatibility**: Complete JavaScript feature parity
  - All Bootstrap 5.3.8 interactive components supported
  - Consistent API with Bootstrap data attributes
  - Enhanced accessibility features
  - Modern JavaScript patterns without jQuery dependency
  - Lightweight and performant implementations
- **Developer Documentation**: Comprehensive component usage guides
  - HTML markup examples for each component
  - JavaScript API documentation
  - Customization and configuration options
  - Accessibility guidelines and best practices
  - Migration guides for existing applications

## v1.1.3 (2025-11-12)

- **Complete CSS Framework Modernization**: Bootstrap 5+ compatible framework with dark theme optimization
  - **Modern Grid System**: Complete Bootstrap 5+ grid implementation with gap-based spacing
    - **12-Column Responsive Grid**: Full breakpoint support (xs, sm, md, lg, xl, xxl)
    - **Auto-sizing Columns**: `col-auto` classes for all responsive breakpoints
    - **Gap-based Spacing**: CSS variables `--ps-gutter-x` and `--ps-gutter-y` for modern spacing
    - **Row Columns Utilities**: `row-cols-*` classes for automatic column distribution
    - **Fixed 3-Card Layout**: Proper gap spacing ensures correct 3-card per row display
  - **Phuse-Specific Variables**: Renamed all CSS variables from `--bs-*` to `--ps-*` for framework branding
  - **Enhanced Component Library**: Modern components optimized for dark themes
    - **Dark Theme Alerts**: Highly visible alerts with light text, colored backgrounds, and left accent borders
    - **Compact Badges**: Content-width badges using `width: fit-content` instead of full width
    - **Modern Cards**: Enhanced card components with hover effects and proper dark theme styling
    - **Form Controls**: Dark theme optimized form inputs with proper focus states
  - **Extended Utility Classes**: Comprehensive spacing, flexbox, and display utilities
    - **Modern Spacing Scale**: Extended spacing utilities (m-6 through m-8, p-6 through p-8)
    - **Complete Responsive Display**: All breakpoints with flex, block, inline, and none utilities
    - **Enhanced Flexbox**: Complete flexbox control with alignment and justification
    - **Modern Typography**: Extended text utilities and color classes
  - **Dark Theme Optimization**: All components designed for excellent dark background visibility
    - **Color Hierarchy**: Primary, secondary, and tertiary background levels
    - **Text Contrast**: Optimized text colors for readability on dark backgrounds
    - **Component Visibility**: Enhanced contrast for alerts, buttons, and interactive elements
    - **Focus States**: Clear focus indicators for accessibility
  - **Performance Optimized**: Efficient CSS with modern selectors and minimal footprint
  - **Bootstrap 5.3.8 Compatibility**: Full compatibility while maintaining Phuse-specific enhancements
- **Interactive CSS Framework Examples**: Comprehensive demonstration system
  - **CSS Framework Examples Page**: Complete showcase at `/examples/css-framework`
  - **Grid System Demonstrations**: Basic grid, responsive 3-card layout, auto-sizing columns
  - **Component Showcases**: Enhanced alerts, compact badges, modern cards
  - **Utility Examples**: Spacing scales, flexbox utilities, responsive display
  - **Dark Theme Features**: Color hierarchy and contrast demonstrations
  - **CSS Variables Showcase**: Phuse-specific variable system explanation
- **Comprehensive CSS Documentation**: Complete framework guide in `docs/css-framework.md`
  - **Quick Start Guide**: Basic HTML structure and grid usage
  - **Component Documentation**: Cards, alerts, badges, buttons with code examples
  - **Utility Reference**: Spacing, flexbox, display, colors, borders, shadows
  - **Dark Theme Guide**: Optimization strategies and color system
  - **Migration Guide**: Converting from Bootstrap with variable name changes
  - **Browser Support**: Compatibility information and performance notes
- **Framework Integration**: Seamless integration with existing Phuse features
  - **Examples Controller Update**: Added CSS framework to examples system
  - **Routing Integration**: Proper URL routing for CSS framework examples
  - **Template System Compatibility**: Works with existing template rendering
  - **Asset Management**: Proper CSS file serving and caching

## v1.1.2 (2025-11-12)

- **Text Utilities System Overhaul**: Complete reorganization and enhancement of text processing utilities
  - **Relocated Core Classes**: Moved all text utilities from `Core/Text/` to `Core/Utilities/Text/` for better organization
  - **Enhanced String Utilities (Str)**: Comprehensive improvements to string manipulation and generation
    - **Advanced UUID Generation**: Multi-version UUID support (v1, v3, v4, v5) with maximum uniqueness guarantees
    - **Cryptographically Secure Random Strings**: Enhanced entropy using `random_bytes()` with additional mixing
    - **Improved Pluralization**: Support for irregular plurals and comprehensive linguistic rules
    - **Enhanced Time Formatting**: Better time elapsed strings with proper pluralization
    - **Base64 Validation Fix**: Corrected inverted logic in `isBase64()` method
    - **Meta Keywords Generation**: Improved keyword extraction with frequency-based sorting
    - **RFC 4122 Namespace Support**: Predefined namespaces for DNS, URL, OID, and X.500
    - **UUID Validation**: Built-in format validation for generated UUIDs
  - **Enhanced Number Utilities (Number)**: Improved number formatting and currency handling
    - **Negative Number Support**: Proper handling of negative values in `shortNumber()`
    - **International Phone Formatting**: Support for 10+ countries with automatic country code detection
    - **Improved Type Safety**: Better parameter validation and union types
    - **Enhanced Currency Formatting**: Flexible decimal and thousands separators
  - **HTML Processing Utilities**: Secure HTML minification with XSS protection
  - **CSS Minification Utilities**: Comprehensive CSS optimization and compression
  - **JavaScript Minification Utilities**: Safe JavaScript compression with string/regex handling
- **Framework Architecture Improvement**: Better utility organization and separation of concerns
  - **Namespace Restructuring**: Moved utility classes to dedicated `Core/Utilities/` namespace
  - **Updated Dependencies**: All framework components updated to use new utility namespaces
  - **Backward Compatibility**: Maintained API compatibility where possible
- **Security Enhancements**: Improved security across all text processing utilities
  - **XSS Protection**: Enhanced HTML escaping and validation
  - **Input Sanitization**: Comprehensive input validation and sanitization
  - **Secure Random Generation**: Cryptographically secure random number generation
- **Performance Optimizations**: Enhanced performance for text processing operations
  - **Efficient Algorithms**: Optimized string processing and UUID generation
  - **Memory Management**: Improved memory usage for large text operations
  - **Caching Compatibility**: Better integration with framework caching systems
- **Comprehensive Documentation**: Complete documentation for text utilities system
  - **Text Utilities Guide**: Detailed usage examples and API documentation in `docs/text-utilities.md`
  - **Migration Guide**: Instructions for upgrading from old `Core\Text` namespace
  - **Security Best Practices**: Guidelines for secure text processing
  - **Performance Tips**: Optimization recommendations for production use

## v1.1.1 (2025-11-12)

- **Complete ORM System Overhaul**: Modern Active Record implementation with enterprise features
  - Comprehensive Model class with relationships (hasOne, hasMany, belongsTo, belongsToMany)
  - Eager loading with `with()` method for relationship optimization
  - Model events/hooks system (saving, created, updated, deleted)
  - Scopes for query filtering and reusable query logic
  - Soft deletes with restore functionality and trashed record access
  - Automatic timestamps (created_at, updated_at) management
  - Attribute casting system (boolean, integer, string, array, json)
  - Accessors and mutators for data transformation
  - Mass assignment protection (fillable/guarded attributes)
  - Hidden attributes for API security
  - Global scopes for application-wide query modifications
- **Database Connection Pooling**: Performance optimization with connection reuse
  - ConnectionPool class for managing multiple database connections
  - Automatic connection health monitoring and cleanup
  - Configurable pool size and timeout settings
  - Improved concurrent request handling
- **Enhanced Database Builders**: Advanced query building capabilities
  - Improved BuildersTrait with additional aggregation methods
  - Enhanced MySQL and PostgreSQL driver support
  - Better query compilation and parameter binding
  - Support for complex joins and subqueries
- **Model Validation Integration**: Automatic validation before save operations
  - Integration with existing Validator system
  - Custom validation rules per model
  - Automatic validation error handling
  - Pre-save validation hooks
- **Query Result Caching**: Intelligent caching system for database queries
  - QueryCache integration with Model class
  - Automatic cache invalidation on data changes
  - Configurable cache lifetime and storage
  - Development-friendly cache management
- **Comprehensive ORM Examples**: Complete demonstration system
  - Full CRUD operations example with relationships
  - Model validation examples
  - Advanced query building demonstrations
  - Real-world usage scenarios
- **Database Documentation**: Complete setup and usage guides
  - ORM examples guide with database schema
  - Model configuration and relationship documentation
  - Performance optimization tips
  - Troubleshooting and best practices

## v1.1.0 (2025-11-10)

- **Refactor Exception System**: Complete overhaul with modern PHP practices and framework integration
  - New BaseException class with type categorization, severity levels, and context data
  - Enhanced Handler class with Core\Log integration and improved error categorization
  - Updated Error class with better template handling and logging integration
  - Enhanced CommonTrait with comprehensive exception throwing methods and assertion helpers
  - Updated Base.php with proper exception handling and SystemException usage
  - Updated Container.php to use new exception types for consistency
  - Removed deprecated E_STRICT references for PHP 8.0+ compatibility
  - Comprehensive error context and user-friendly messages throughout
- **Update HTML Components System**: Complete rebuild with enterprise-grade security
  - 30 secure HTML components with automatic XSS protection
  - Factory pattern architecture with fluent API
  - Enhanced ComponentTrait with bulk operations and CSS utilities
  - Comprehensive documentation and usage examples
  - Zero XSS vulnerabilities
- **Refactor Image Component**: Complete overhaul with modern PHP practices
  - Enhanced error handling and validation with comprehensive security checks
  - Integration with framework's Core\Log system for consistent logging
  - Configuration management with ImageConfig class
  - Support for JPEG, PNG, GIF, WebP formats with quality control
  - Advanced operations: resize, crop, rotate, compress, watermark
  - Comprehensive documentation moved to docs/image-utilities.md
  - Unit tests and usage examples
- **Refactor Upload Utility**: Complete security and functionality overhaul
  - Enhanced security with intelligent XSS protection for text files only
  - Integration with framework's Core\Log system for consistent logging
  - UploadConfig class for flexible configuration management with preset profiles
  - Improved validation with detailed error messages and MIME type checking
  - Secure filename handling with sanitization and unique naming
  - Comprehensive documentation moved to docs/upload-utilities.md
  - Unit tests and professional usage examples
  - Enhanced error handling and framework integration
- **Refactor Template System**: Complete overhaul with modern PHP practices and enhanced functionality
  - Enhanced error handling with proper exception throwing and catching capabilities
  - Improved security with safe variable extraction and input validation
  - Fixed condition evaluation logic for better template parsing reliability
  - Added comprehensive PHPDoc documentation throughout the template system
  - Updated ParserInterface with better type declarations and documentation
  - Enhanced template parsing with improved regex patterns for better performance
  - Added proper backward compatibility for Error class constructor
  - Integrated template system with framework's exception handling architecture
- **Add Template System Examples**: Comprehensive demonstration system with web interface
  - Created ExamplesController with 8 different example types showcasing all template features
  - Added interactive web interface at `/examples` for easy access to demonstrations
  - Created 5+ example templates in `App/Views/examples/` covering all use cases
  - Added routing configuration for all example endpoints
  - Updated documentation with comprehensive template system guide in `docs/template-system.md`
  - Enhanced README.md with examples section and access instructions
  - Provided real-world scenarios including e-commerce, dashboards, and blog templates

## v1.0.3 (2025-10-21)

- Added comprehensive Dependency Injection (DI) Container system with automatic dependency resolution
- Implemented Middleware System with stack-based processing and request/response modification
- Added unified Cache System with multiple drivers (File, Memory) and advanced features
- Added support for middleware groups in Router class for better organization
- Enhanced type safety with PHP 8.2+ type declarations throughout core classes
- Integrated DI container with middleware system for better dependency management
- Added comprehensive documentation for both DI container and middleware features
- Improved code organization and separation of concerns across the framework

## v1.0.2a (2025-10-21)

- Removed Versioning information on code files
- Fixed session issue on local machine

## v1.0.2 (2025-09-13)

- Added Database Query Caching system
- Added Template Caching for improved performance
- Enhanced cache configuration options
- Improved documentation for caching features
- Optimized template rendering performance
- Core/Router - Added handle for empty url
- Core/Template/ParserTrait : Update the parseForEach method to not replace string that is outside the brackets scope
- Core/Router : Handling local machine routing

## v1.0.1 (2025-2-28)

- Added support for multiple HTTP methods in Router class
- Added Route Caching in Router class
- Added DocBlock to Core files
- Fixed namespace resolution issues in Router class
- Improved session system for better security and performance
- Improved Router class for better performance and flexibility
- Improved Base class for better performance and flexibility

## v1.0.0 (2023-11-21)

- Initial release of Phuse 1, based on collective and collaborative framework named 'Orceztra'(discontinued personal project).
