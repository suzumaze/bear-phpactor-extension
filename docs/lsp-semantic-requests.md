# BEAR semantic LSP requests

Position-based navigation continues to use the standard LSP methods
`textDocument/definition`, `textDocument/references`, `textDocument/hover`,
`textDocument/completion`, and `textDocument/documentLink`.

The requests below are read-only custom requests for queries that start with a BEAR
identifier instead of a text-document position. A client should not create a fake
document merely to call a standard positional method. These methods are not a
replacement for standard LSP navigation.

## Contract evolution and discovery

The public `bear/*` custom requests form the `bear-semantic` protocol. Clients enter
through `bear/project/info` and discover the currently available request names and
semantic capabilities in `data.requests` and `data.capabilities`. They should test the
specific request or capability they need instead of selecting a version of the whole
API.

The previously published `data.semanticApiVersion` remains `1` as a deprecated
compatibility member. New clients must not use it for negotiation or capability
decisions; it is retained so clients following the earlier contract continue to work.

The contract evolves additively. The server may add a request, an optional request
parameter with a default, an optional response member, or an advertised capability.
Clients must ignore unknown object members. Published request names, members, value
types, meanings, and statuses remain stable. A genuinely incompatible meaning is
introduced under a new request or capability name and may coexist with the old one;
it does not create a new version of every unrelated request.

The contract snapshot is
[`tests/Contract/semantic-query-contract.json`](../tests/Contract/semantic-query-contract.json).
It is a regression oracle, not a version-negotiation mechanism. Its test verifies all
public method names, handler argument names/types/defaults, success envelope and
top-level data members, failure envelope, error members, and the complete status set
against live handler responses.

For standard `textDocument/hover`, a recognized Resource URI literal returns its
resolved class, workspace-relative path, public `on*` methods, and outgoing
Link/Embed count. Non-BEAR positions continue through Phpactor's built-in PHP Hover.
A valid but unresolved or unsafe Resource URI returns an empty Hover instead of a
generic PHP string description. This is implemented as a narrow middleware because
the supported Phpactor version exposes one Hover handler rather than a provider chain.

In `aura.route.php`, the first static string argument of Aura.Router `route`, `get`,
`post`, `put`, `patch`, `delete`, `head`, and `options` calls (or their named `name:`
argument) returns standard Hover
with the route name and resolved Page Resource URI, class, and workspace-relative
path. HTTP path arguments, `attach`, dynamic expressions, and quote boundaries
continue to Phpactor. A recognized route whose Resource is missing, ambiguous,
invalid, or unsafe returns an empty Hover without guessing from the HTTP path.

Standard `textDocument/references` at the same Route name resolves the Page Resource
through the same Route query used by Definition. It returns Route declarations and
Resource URI literals that resolve to that exact Page Resource. HTTP path arguments and
missing or ambiguous Routes return no BEAR references. Route-file scanning is restricted
to the workspace-local `aura.route.php` and bounded to 1 MiB.

Static Ray.MediaQuery `DbQuery` IDs and legacy Ray.QueryModule `@Query("id")`
docblock IDs return standard Hover with the query ID and resolved
workspace-relative SQL path. Attribute recognition follows the actual ID argument:
the first positional argument or `id:`; `type:`, `factory:`, later arguments,
dynamic expressions, foreign attributes, and quote boundaries continue to Phpactor.
SQL contents are never included. A recognized missing, invalid, or unsafe query ID
returns an empty Hover without trying another convention.

Standard `textDocument/references` at the same static SQL ID returns `DbQuery` and
legacy `@Query` sites only when the ID resolves to an existing SQL file. Equal strings,
foreign attributes, non-ID arguments, dynamic expressions, and IDs without a SQL file
are not references. Scanning is restricted to canonical PSR-4 roots inside the workspace,
with each PHP input limited to 1 MiB and results ordered deterministically. With
`includeDeclaration: true`, the existing Definition locator also supplies the SQL file
as the declaration location.

The same standard Hover method recognizes only the first string argument of
`#[Alps('descriptorId')]` (including the supported fully-qualified spellings). It
returns the workspace-relative profile, bounded descriptor fields, and up to 20
deterministically ordered incoming and outgoing explicit local relationships:
`contains`, local-fragment `href`, and local-fragment `rt`. It never fetches external
references or infers a Resource from descriptor names. An unresolved or unsafe ALPS
descriptor returns an empty Hover; other attribute arguments and ordinary PHP
positions continue to Phpactor.

Standard `textDocument/references` on that static `Alps` argument returns PHP
attribute usages resolving to the same profile path and descriptor byte offset. This
prevents an equal ID in another project/profile from being conflated. Missing or
duplicate descriptors return no BEAR references; `includeDeclaration: true` adds the
descriptor definition in the profile. Profile `contains`, `href`, and `rt` edges are
kept as structured relationships in `bear/alps/describeDescriptor` and Hover instead
of being flattened into ordinary attribute references.

Static Twig and Qiq template references supported by Definition also return standard
Hover with the engine, original name, and resolved workspace-relative path. Twig
recognition is limited to `.html.twig` documents or the `twig` language ID. Qiq Hover
recognition is deliberately narrower than the legacy Definition heuristic: the document
must use the `qiq` language ID or live below `var/qiq/template`. Dynamic expressions,
Twig block names, comments, and quote boundaries continue to Phpactor. A recognized
static reference that is missing, invalid, or unsafe returns an empty Hover without
guessing another target. For PHP-associated template documents, ALPS, explicit Schema,
SQL, Route, and Resource URI semantics are checked first so existing BEAR Hover
behavior remains unchanged.

Standard `textDocument/references` on those static template names resolves every
candidate in its own document context and returns only sites targeting the same
canonical template. Twig scanning is limited to `src/Resource` and `var/templates`;
Qiq scanning is limited to the Qiq directory: the directory BEAR.QiqModule is given, or
`var/qiq/template` (see `bear/template/forResource`). Definition still resolves Qiq names
in `var/qiq/template` only. Each source is capped at 1 MiB, Qiq
relative names are resolved from each source file, and ordinary PHP `render()` calls,
dynamic expressions, comments, unresolved targets, and unsafe paths are excluded.

Explicit BEAR `#[JsonSchema(...)]` file references return standard Hover with the
request/response kind, resolved workspace-relative path, top-level types, and up to
20 deterministically ordered top-level properties with their declared types and
required flag. Recognition follows the BEAR attribute contract: the first positional
argument and `schema:` are response schemas, while `params:` is a request schema;
`key:`, `target:`, later positional arguments, dynamic expressions, foreign attributes,
and quote boundaries continue to Phpactor. Raw JSON and `$ref` targets are not returned
or expanded. A recognized missing, malformed, invalid, or outside-workspace schema
returns an empty Hover without guessing another target.

Standard `textDocument/references` on one of those explicit Schema arguments resolves
each candidate through the same Schema query and returns only attributes targeting the
same canonical Schema file. Request and response Schemas remain distinct; convention
Schemas, foreign attributes, unsupported arguments, dynamic expressions, and missing
files are not mixed in. SQL and Schema reference queries share a bounded PSR-4 PHP
source scanner with workspace containment, canonical deduplication, a 1 MiB per-file
limit, and deterministic paths. `includeDeclaration: true` also returns the Schema file.

Compatibility note: in the supported Phpactor release, extension middleware runs
before the built-in trace, shutdown, and cancellation middleware, and there is no
Hover provider chain. The BEAR middleware therefore performs only syntactic
recognition there and remaps a recognized request to a registered internal handler;
semantic querying and response creation still pass through Phpactor's lifecycle
middleware. Recognition itself is consequently outside cancellation and trace timing.
For PHP documents the deterministic recognition order is ALPS, explicit Schema, SQL,
Route, Resource URI, then Template; context-specific attributes and route declarations
therefore cannot be misclassified as generic string semantics. This shim should move
to an upstream Hover provider chain when Phpactor exposes one.

All paths supplied by a caller are relative to the workspace root. Successful paths
in responses are also workspace-relative. Every response has this envelope:

```json
{
  "status": "ok",
  "data": {},
  "candidates": [],
  "provenance": [
    {
      "source": "file",
      "path": "src/Resource/App/User.php",
      "freshness": "saved"
    }
  ]
}
```

`status` is one of `ok`, `not_found`, `ambiguous`, `invalid_input`, `unsupported`,
`parse_error`, `engine_unavailable`, `outside_workspace`, or `timeout`. `data` is
non-null only for `ok`. A failed query may add an optional `partial` member when it
proves a narrower result without proving the requested target. In particular,
`bear/template/forResource` returns `not_found` with no successful `data` and a
`partial` object containing the resolved Resource and ordered `searched` convention
paths when the Resource exists but no template does. Phpactor's stdio serializer omits
every member whose value is null, at any depth of the response, so `data` and a null
template `path` are absent on the wire even though direct in-process handler calls
represent them as null. A member can therefore be absent on the wire for two reasons:
the handler left it null, or never set it. Where this document calls a member absent
without telling these apart, only one of them occurs; a member that can be absent both
ways uses a string value for one of them, as `declaredVariant` does with `"none"`.
Failed results also contain an `error` object with a stable snake_case `code` and a safe
human-readable `message`; no exception trace is exposed.

`provenance` records the workspace-relative evidence used by the semantic query.
Disk-backed facts use `freshness: saved`; `buffer` is reserved for a future query that
actually reads an LSP document buffer. `source: derived` carries no path and marks a
result composed from other evidence. Token-specific evidence can additionally contain
`byteRange: {start, end}`. When each returned item already carries its own position, as in
`bear/resource/references`, `bear/resource/incomingRelations` and `bear/resource/describe`,
provenance lists each file once without a range. Provenance is deduplicated and sorted
deterministically, and
its DTO rejects absolute paths, parent traversal, and Windows absolute paths.

`bear/project/info` is the connection, API-version, and capability check for headless clients. It
reports only workspace-relative project and PSR-4 paths. Missing, invalid, symlinked,
or otherwise outside-workspace PSR-4 roots are counted in `excludedPsr4Roots` and are
not exposed. `versions` contains only runtime packages whose versions can be detected;
`compatibilityIssues` is empty unless a known, safely comparable incompatibility is
present.

## Standard LSP diagnostics

The diagnostic provider named `bear` uses the current LSP document buffer as its
source and saved workspace files as reference targets. It publishes standard
`textDocument/publishDiagnostics` warnings with `source: "bear"`, the stable project
diagnostic code, and structured `status`, `subject`, and `details` data. Only the
current existing file is analyzed, so an edit does not trigger a full project scan.

The provider covers direct static Resource calls through `$resource` or
`$this->resource`, plus Route, SQL, JsonSchema, ALPS, and Twig/Qiq references. URI-like
data in constants, prefix tests, exception arguments, and assertions is not a Resource
call and is therefore not diagnosed. As in the project query, SQL, Schema, and ALPS checks are omitted when the
corresponding supported convention root does not exist. Newly created files must be
saved once before the workspace boundary can be established. Resource parse failures,
Link/Embed target-method checks, and contract comparisons remain exclusive to the
saved-project `bear/project/diagnostics` request because they require project-wide
context or do not have a precise current-buffer range.

Phpactor's normal `language_server.diagnostics_on_open`, `_on_update`, `_on_save`, and
`diagnostic_sleep_time` settings control scheduling. If
`language_server.diagnostic_providers` is set explicitly, include `bear` to enable this
provider or omit it to disable the provider.

`bear/project/diagnostics` scans bounded saved sources and returns a deterministic,
limited item list plus the complete diagnostic count for the scanned set. Individual
missing, ambiguous, invalid, or malformed references are diagnostic items; they do not
make the outer result fail. Each item contains a stable snake_case `code`, the underlying
semantic `status`, a concise `subject`, a workspace-relative source `path`, an optional
byte range, and bounded structured `details`. It checks direct static Resource calls, Route,
SQL, JsonSchema, ALPS, and Twig/Qiq references; Resource parse failures; resolved
Link/Embed target methods; full `$this->body = ...` assignments in a method with `#[Embed]`;
and exact-name-presence contract differences. It does not
report absent convention templates or Schemas merely because those optional artifacts
do not exist, and it does not treat `unsupported` or `outside_workspace` as project
breakage by default. Contract items explicitly mean exact name presence only, not type,
meaning, or behavioral compatibility; their `status: ok` means the comparison query
succeeded, while the diagnostic `code` records the observed mismatch. SQL references
are checked only when the supported `var/db/sql` convention root exists. A missing root
may mean the application configured another Ray.MediaQuery directory, which cannot be
safely inferred from arbitrary PHP configuration. Schema references are checked only
when their corresponding `var/json_validate` or `var/json_schema` directory exists;
ALPS descriptors are checked only when `apidoc.xml` exists. `skippedChecks` identifies
the omitted checks (`sql_references`, `request_schema_references`,
`response_schema_references`, or `alps_descriptors`), not a clean result.

`#[Embed]` puts each `rel` into the body before the method runs (`_self` copies the target's
body in). A later full `$this->body = ...` drops those keys.
`embed_body_replaced_on_early_exit` reports such an assignment inside a block that ends by
leaving the method with `return` or `throw` (an `if`, `elseif` or `else` block, braced or in
alternative syntax), which usually replaces the body on purpose, for example with an error
message. `embed_body_replaced` reports every other one, including assignments in loops and in
conditional blocks that fall through. Both use `status: ok` and give `details.line` (1-based)
and `details.rels`, and both are reported whether or not the body names could be proven.
Compound operators and right-hand sides that read `$this->body` (`[...$this->body, ...]`) keep
the keys and are not reported. Closures, arrow functions and anonymous classes are not
entered, and assignments made inside helper methods are not seen.
`limit` defaults to 100 and accepts 1–200, preserving the v0.1.7 input range.
`offset` advances through the stable diagnostic ordering. Resource discovery is
complete; a page may contain fewer than `limit` items because an approximate 56 KiB
serialized-item-and-provenance budget also applies. Advance `offset` by the number of
items actually returned until `truncated` is false. The budget reserves room for the
envelope; it is not a strict wire-size guarantee, particularly for a single oversized item.
Contract-only name lists inside `details` are capped at five names per surface and
include complete per-surface totals plus `detailsTruncated`.
Resource-call items include `referenceKind: direct_resource_call`, the call and source/
target methods, `confidence: high`, and a `sourceSet` of `source` or `test`. Test calls
remain visible because an actual call can still be a broken test; incidental test data
does not become a diagnostic.

`bear/project/contractCoverage` is an adoption report, not an error report or quality
score. For each saved Resource method it inspects three surfaces: request Schema,
response Schema, and the method's ALPS descriptor. A surface state is `available`,
`absent`, `dynamic`, `unresolved`, or `not_applicable`; the underlying semantic
`status` and subject are preserved separately. A request Schema is `not_applicable`
only when the method has no parameters and no statically observable request Schema.
`absent` means no adopted artifact was found, **not** that the method requires one.
The `app`/`page` URI scheme does not prove whether a Resource is externally reachable
or rendered as JSON or HTML; API contexts may expose `app` Resources. Consequently,
the query does not infer Schema applicability from the scheme alone.
`covered` means every applicable surface is available, while `gaps` names the surfaces
that are absent, dynamic, or unresolved. `summary` counts every analyzed method in the
scanned Resource set, even when `items` is limited. Its `schemes.app` and `schemes.page`
subtotals separate source URI schemes without interpreting public exposure. Set `scheme`
to `app` or `page` to select a scheme before pagination, and `gapsOnly` to return only
methods with at least one adoption opportunity. `total` remains the complete analyzed
method count while `matchingTotal` is the count selected by those filters. `offset` pages through the stable
selected order. Resource discovery itself is complete. `scannedResources` and
`analyzedResources` expose the analyzed scope; `resourceScanTruncated` is retained as
a stable published member and is `false` for this complete scan. The query uses saved source only and returns at most
100 items per page. The same approximate serialized-item-and-provenance budget may
return fewer items; advance `offset` by the returned item count until `truncated` is
false. It is not a strict wire-size guarantee for a single oversized item.

`bear/di/bindings` inventories direct saved-source `bind()` chains inside workspace
classes whose saved-source inheritance chain reaches Ray.Di's `AbstractModule` or
BEAR.Package's `AbstractAppModule`. It recognizes `to`, `toProvider`, `toInstance`,
`toConstructor`, `toNull`, and untargeted bindings, together with `annotatedWith`
qualifiers and explicit `in` scope declarations, following Ray.Di 2.x `Bind` method
signatures; positional and named arguments are both read. Class names and qualifiers must
be literal strings or statically resolvable `::class` expressions. Static declarations
remain source facts: providers, constructors, and instance expressions are never executed.
`$this->bind()` without an argument reports `sourceType` as an empty string, matching
Ray.Di's default interface.

Each item preserves `state`, `module`, `sourceType`, `targetType`, `reason`, `path`,
and `byteRange`, and adds:

| Field | Meaning |
| --- | --- |
| `kind` | `class`, `provider`, `instance`, `constructor`, `null`, or `untargeted` |
| `qualifier` | Explicit qualifier; absent when none is declared or it is unresolved |
| `scope` | Declared `in()` scope normalized to `singleton` or `prototype`; absent when none is declared or it is unresolved |
| `valueType` | For instance bindings, a PHP `gettype()` name (`string`, `integer`, `double`, `boolean`, `NULL`, `array`, `object`) fixed by the expression form alone: literals, `::class`, explicit casts, or `new`; otherwise absent |

The `kind` values are stable protocol identifiers, not user-facing Ray.Di terminology.
In a Japanese display, label `class` as **リンク束縛** (`to()`), `provider` as
**プロバイダー束縛** (`toProvider()`), `instance` as **インスタンス束縛**
(`toInstance()`), `constructor` as **コンストラクター束縛** (`toConstructor()`),
`null` as **Nullオブジェクト束縛** (`toNull()`), and `untargeted` as
**アンターゲット束縛** (a concrete-class `bind()` without a target method).
**束縛アトリビュート** (`annotatedWith()` / `#[Named]`) and scope (`in()`)
are additional properties of a binding, not alternative `kind` values.
Ray.Di's **コンテキストプロバイダー束縛** specifies a context argument to
`toProvider()`; it is distinct from the BEAR.Sunday application context selected
by this query's `applicationContext` parameter. Multibindings and built-in
bindings are not claimed as complete by this direct `bind()` inventory.

A `resolved` state means the declaration's supported syntax was read, not that the
runtime dependency resolves. Instance and constructor argument expressions are not
returned; `toInstance()` exposes only the expression's known type, when available.
`scope` records the declared `in()` argument only; omitted scope does not establish a
runtime scope. Accepted scope forms are the `Ray\Di\Scope::SINGLETON`/`PROTOTYPE`
constants (resolved through `use` imports) and the exact literals `'Singleton'`/`'Prototype'`.
The provider `context` and the `toConstructor()` `postConstruct` arguments are checked for
static readability but are not reported as separate fields.

Inspect `reason` on `unresolved` items; known parts remain available. The earliest
problem in the chain wins:

| Reason | Meaning |
| --- | --- |
| `binding_source_not_static` | `bind()` argument is not a literal or `::class` |
| `binding_chain_unsupported` | The chain calls a method other than the recognized `Bind` methods |
| `binding_multiple_targets` | More than one target method in one chain |
| `binding_operation_repeated` | `annotatedWith()` or `in()` called twice |
| `binding_qualifier_after_target` | `annotatedWith()` follows the target; Ray.Di has already registered the unqualified binding |
| `binding_scope_before_target` | `in()` precedes the target; Ray.Di discards that scope when the target is set |
| `binding_arguments_unsupported` | Spread, unknown named, surplus, or missing required arguments |
| `binding_qualifier_not_static` | `annotatedWith()` argument is not a literal or `::class` |
| `binding_scope_not_static` | `in()` argument is neither a literal nor a `Ray\Di\Scope` constant |
| `binding_scope_unknown` | `in()` literal is not exactly `Singleton` or `Prototype` |
| `binding_target_not_static` | Target class or provider is not a non-empty literal or `::class` |
| `binding_provider_context_not_static` | `toProvider()` context is not a literal |
| `binding_constructor_arguments_not_static` | `toConstructor()` name mapping is not a literal string or literal string array |
| `binding_constructor_injection_points_not_static` | `toConstructor()` receives `InjectionPoints` other than literal `null` |
| `binding_constructor_post_construct_not_static` | `toConstructor()` `postConstruct` is neither a literal nor `null` |
| `binding_untargeted_type_missing` | `bind()` without a type and without a target |
| `binding_chain_retained` | The `Bind` is assigned to a variable or property; later statements may add a qualifier, target or scope that this chain reader does not follow |

Null item members are omitted by the stdio transport.

Without `applicationContext`, the result is a project-wide declaration inventory.
With a literal context such as `dev-html-app`, it is restricted to workspace modules
selected by BEAR.Package's context naming convention, project-local inheritance,
and statically named `install()`/`override()` edges. Vendor-only context segments and
dynamic module expressions are omitted from this inventory rather than guessed; their
boundaries are visible in `bear/di/moduleGraph`. The query does not apply override
precedence, expand providers, multibindings, or assisted injection, or establish which
binding wins. The query does not execute Modules or create a container.

`bear/aop/pointcuts` inventories static `bindInterceptor` and
`bindPriorityInterceptor` declarations from the same module sources and accepts the
same optional `applicationContext` scope. It preserves the
supported Ray.Aop matcher syntax as a structured tree: `any`, `annotatedWith`,
`subclassesOf`, `startsWith`, `logicalOr`, `logicalAnd`, and `logicalNot`. Static
interceptor arrays are reported without instantiating them. The query does not evaluate
the matcher against project classes or claim that interception is active or woven.
Dynamic and unsupported arguments are retained as reasoned `unresolved` entries.

`bear/di/moduleGraph` accepts an optional literal `applicationContext`. With one, it returns the
existing saved-source context graph: segments expose both application and BEAR.Package candidates;
workspace roots are followed through project-local inheritance and statically named
`install()`/`override()` calls. External targets and dynamic expressions remain visible as bounded
edges instead of being guessed. Without a context, it returns `view: workspace_source_map`: all
workspace Ray Module candidates in deterministic FQCN/path order, with `extends`/`install`/`override`
edges, class source location, and direct source call-site counts for bindings and interceptors.
The unscoped result is capped at 300 module nodes and 1,200 edges; `coverage.totalModules`,
`coverage.totalEdges`, and `truncated` show when those output caps apply. Use each node's
`declarationsRequest` and exact `module` name to open `bear/di/moduleDeclarations`. In either view,
vendor modules are not expanded, dynamic edges remain unknown, control flow and precedence are not
evaluated, and no runtime container is built.

`bear/di/moduleDeclarations` requires an exact Module FQCN and lists that workspace Module's direct
`bind()` and interceptor declarations with source locations. `applicationContext` is optional:
without it, the result is a source-only view; with it, `contextMembership` overlays the static module
graph. `not_observed_in_workspace_graph` does not prove the Module is excluded, since vendor modules
and dynamic edges are not expanded; unresolved graph edges produce `unknown`. Binding and pointcut
inventories page independently, so a response may contain up to twice `limit` items, and either
list may stop early at the page byte budget. `offset` seeds both lists; `bindingsOffset` and
`pointcutsOffset` override it per list. To read everything, advance each list's own offset by the
number of items it returned while that list is `truncated`. Each category reports its own
`offset`, total and truncation status. Binding facts are a safe
projection and never include source expressions or constructor argument values. Winner resolution is
not joined; use `bear/di/bindingLookup` for source-selected binding evidence. Source structure and
context-selected membership remain separate facts, not a runtime container view.

`bear/attribute/catalog` discovers available PHP attribute definitions independently of their
usage. Optional context evaluation adds AOP condition references, not proof of application.
`bear/aop/applications` requires a context and reports source-matched Resource `on*` handlers (or an explicitly named public method) and
interceptor order under the reported PHP-attribute model, following source-selected DI class
replacements. Both requests are bounded, never execute application PHP, and preserve unknowns.
Catalog constructor defaults are omitted. Read the [DI/AOP inspection boundaries](di-inspection.md)
before interpreting source matches as behavior. These requests advertise `attributeCatalog`
and `aopApplications` capabilities and use limits of 1–100 (default 50), with nonnegative offsets.

For AOP results, `unknownSummary` explains the legacy occurrence totals:

- `unknownTotal = compositionOccurrences + resourceOccurrences + applicationOccurrences`.
- `unresolvedPointcutTotal = unresolvedPointcutRegistrations + applicationOccurrences`.
- `resourceMethodsEvaluated` counts methods evaluated before interceptor/attribute filters;
  `filterMatchedMethods` and `filterMatchedApplicationOccurrences` describe matching rows
  before result pagination. URI and method filters already restrict the evaluation scope.
- `groups.items` groups occurrences by scope, reason and declaration location, independently
  of the 100-entry raw unknown list. Inspect `groups.total` and `groups.truncated`.
  An application group's `affectedMethodCount` counts distinct Resource methods;
  `composedRegistrations` counts all composed pointcuts at that declaration location, before
  annotation-key replacement. These numbers are not counts of distinct application defects.

`bear/app/contexts` lists source-declared context candidates and their entry-point locations.
It never selects a context or asserts runtime usage. Inspect `scanTruncated`, `skippedFiles`,
`unresolvedTotal` and per-item `sourcesTruncated` before treating the list as complete.
It recognizes BEAR.Package Injector calls and Compiler Bootstrap invocation, with context
in the second positional argument or named `context` argument. Limited static, single-return
Injector wrappers are also recognized for positional callers; inspect `coverage.wrapperResolution`.
`getOverrideInstance()` contributes context candidates only. Its extra Module is not applied
to a context-only lookup (`coverage.overrideModulesApplied: false`).

`bear/di/bindingLookup` requires `applicationContext`; it returns selected binding candidates
and local retained/discarded decisions, with declaration paths/lines and module import paths.
`type` and `name` are optional exact filters (empty strings select scalar types/unqualified names).
`overridesOnly` selects conflicting declarations; `resourcesOnly` selects known Resource
subclasses in the key, selected target or discarded target. Filtering precedes pagination.
Every item is `provisional` if composition has any unknown; `source_selected` is selection under
supported source rules, never a runtime observation. An item is `branch_dependent` when its
`to()`/`toProvider()` target is a ternary whose condition is unknown and whose arms are class
strings: `selected.target` is absent, `selected.branches` lists both targets (`condition_true`,
`condition_false`), and `selected.condition` gives the condition's path, line and the variable
names it reads through `getenv()` (never their values). The matching unknown has reason
`target_branch` and also carries the bound `type`, `name`, `branches` and `condition`. Empty results do not prove unboundness.
`decisionTotal`/`decisionsTruncated` and `unknownTotal`/`unknownsTruncated` describe independent
bounds. Raw instance values, environment values and source expressions are not returned. See [DI inspection](di-inspection.md)
for coverage, context handling, archive branches and the AOP work that remains.

`bear/di/container` composes the container that BEAR.Package would build for a literal
`applicationContext`, from saved source only. Unlike the inventories above it reads the
workspace's installed vendor modules as data: Composer autoload metadata is read from
`composer.json` and `vendor/composer/installed.json` (never `vendor/autoload.php`), and
module classes are interpreted, not loaded. Composition follows Ray.Di 2.23 write semantics
(`bind()` replaces, `install()` and module chaining keep the existing binding, `override()`
lets the overriding module win, `rename()` moves an index) and the BEAR.Package composition
root named in `coverage.compositionRecipe`. Files outside the workspace root, including
Composer path repositories that resolve outside it, are not read.

Each item carries `index` (`type-name`, as Ray.Di keys it), `type`, `name`, `kind`
(`dependency`, `untargeted`, `provider`, `null_object`, `object`, or a `gettype()` name for
instances), `target`, and the owning `module`. Instance values are never evaluated: a value
known only at runtime keeps its type when the source fixes it (for example a string cast)
and is otherwise reported with kind `unknown`.
`events` counts bind, replace, keep, and move writes; `modules` counts current owners.
`unknowns` lists every place the interpreter stopped instead of guessing, with a reason,
path, and line — typically a branch whose condition depends on an environment value.
An optional `environment` object is an explicit environment profile: `getenv()` returns the
listed string values and `false` for every other variable, so branches that depend on the
environment can be decided the way one deployment would decide them. Without it,
environment values stay unknown. Environment files such as `.env` or `env.json` are never read.
`coverage.aopWeavingResolved` is false: AOP-woven class names depend on file modification
times and the runtime temporary directory, so they are not reproduced. The composition is
not the runtime container and does not prove that dependencies resolve.

Both inventories filter before stable offset pagination, return at most 100 items per
page, and use the same approximate serialized-byte budget as other project reports.
DI filtering matches an exact binding `type`; AOP filtering matches an exact
`interceptor`. They scan only workspace-contained Composer PSR-4 PHP roots and never
load module PHP, construct a DI container, or execute the application.

## Methods

| Method | Params | Successful data |
|---|---|---|
| `bear/project/info` | `{contextPath?}` | `{semanticApiVersion, semanticProtocol, requests, workspaceName, projectPath, composerPath, psr4Roots, excludedPsr4Roots, resourceCount, capabilities, versions, compatibilityIssues}` |
| `bear/project/diagnostics` | `{contextPath?, limit?, offset?, applicationContext?}` | `{items, total, offset, truncated, scannedFiles, scannedResources, resourceScanTruncated, skippedChecks}` |
| `bear/project/contractCoverage` | `{contextPath?, limit?, offset?, gapsOnly?, scheme?, applicationContext?}` | `{items, total, matchingTotal, offset, truncated, gapsOnly, scheme, scannedResources, analyzedResources, resourceScanTruncated, summary}` |
| `bear/di/bindings` | `{contextPath?, type?, limit?, offset?, applicationContext?}` | `{items, total, offset, truncated, scannedModules, unresolved, type, applicationContext}` |
| `bear/di/moduleGraph` | `{applicationContext?, contextPath?}` | `{view?, applicationContext, segments, modules, edges, truncated, coverage}` |
| `bear/di/moduleDeclarations` | `{module, applicationContext?, contextPath?, limit?, offset?, bindingsOffset?, pointcutsOffset?}` | `{applicationContext, module, contextMembership, bindings, pointcuts, bindingSelection, coverage}` |
| `bear/app/contexts` | `{contextPath?, limit?, offset?}` | `{items, total, offset, truncated, selectedContext, scannedFiles, skippedFiles, scanTruncated, unresolved, unresolvedTotal, unresolvedTruncated, coverage}` |
| `bear/di/bindingLookup` | `{applicationContext, type?, name?, contextPath?, limit?, offset?, overridesOnly?, resourcesOnly?, environment?}` | `{applicationContext, type, name, overridesOnly, resourcesOnly, items, total, offset, truncated, unknowns, unknownTotal, unknownsTruncated, coverage}` |
| `bear/di/container` | `{applicationContext, contextPath?, limit?, offset?, environment?}` | `{applicationContext, appName, items, total, offset, truncated, events, modules, unknowns, coverage}` |
| `bear/aop/pointcuts` | `{contextPath?, interceptor?, limit?, offset?, applicationContext?}` | `{items, total, offset, truncated, scannedModules, unresolved, interceptor, applicationContext}` |
| `bear/aop/applications` | `{applicationContext, uri?, interceptor?, attribute?, method?, contextPath?, limit?, offset?, detail?, includeUnknowns?}` | `{applicationContext, items, total, offset, truncated, unknowns, unknownTotal, unresolvedPointcutTotal, coverage}` |
| `bear/attribute/catalog` | `{applicationContext?, attribute?, contextPath?, limit?, offset?}` | `{applicationContext, items, total, offset, truncated, scannedFiles, skippedFiles, scanTruncated, unknowns, unknownTotal, coverage}` |
| `bear/resource/resolve` | `{uri, contextPath?, applicationContext?}` | `{uri, fqn, path}` |
| `bear/resource/list` | `{scheme?, prefix?, limit?, offset?}` | `{resources, total, offset, truncated}` |
| `bear/resource/describe` | `{uri, contextPath?, incomingLimit?, applicationContext?}` | `{resource, methods[{name, parameters, responseBody, sourcePath, declaringClass}], methodsIncomplete?, layout?, classAttributesNotRead?, declaredBody?, relationsOut, relationsOutCoverage, referencesOut, referencesOutCoverage, relationsIn, templates, schemas}` |
| `bear/resource/attributes` | `{uri, contextPath?, applicationContext?}` | `{resource, attributes, layout?, classAttributesNotRead?, argumentPolicy}` |
| `bear/resource/attributeIndex` | `{scheme?, prefix?, limit?, offset?}` | `{items[{resource, status, attributes, layout?, classAttributesNotRead?}], total, offset, truncated, argumentPolicy}` |
| `bear/resource/incomingRelations` | `{uri, contextPath?, limit?, applicationContext?}` | `{resource, available, items, total, truncated, unresolved, unresolvedTotal, unresolvedTruncated}` |
| `bear/resource/references` | `{uri, contextPath?, limit?, applicationContext?}` | `{resource, references, total, truncated}` |
| `bear/resource/followLinks` | `{uri, contextPath?, method?, linker?, applicationContext?}` | `{uri, status, message?, segment?, root, links, walks, divergesAt}` |
| `bear/contract/compare` | `{uri, method?, schemaKind?, descriptorId?, contextPath?, applicationContext?}` | `{resource, method, schemaKind, surfaces, comparison}` |
| `bear/route/resolve` | `{route, contextPath?}` | `{route, resource}` |
| `bear/sql/resolve` | `{queryId, contextPath?}` | `{queryId, path}` |
| `bear/template/resolve` | `{engine, name, contextPath?}` | `{engine, name, path}` |
| `bear/template/forResource` | `{uri, engine, contextPath?, applicationContext?}` | `{resource, engine, path, searched}` |
| `bear/alps/resolveDescriptor` | `{descriptorId, contextPath?}` | `{descriptorId, profilePath, byteOffset}` |
| `bear/alps/describeDescriptor` | `{descriptorId, contextPath?}` | `{descriptorId, profilePath, byteOffset, type, name, rt, href, rel, doc, def, tag, title, relationsOut, relationsIn}` |
| `bear/schema/resolveNamed` | `{fileName, kind, contextPath?}` | `{kind, source, path, titleByteOffset, resource}` |
| `bear/schema/forResource` | `{uri, kind?, contextPath?, method?, applicationContext?}` | `{kind, source, path, titleByteOffset, resource}` |
| `bear/schema/describeNamed` | `{fileName, kind, contextPath?}` | `{kind, source, path, titleByteOffset, resource, available, types, properties}` |
| `bear/schema/describeForResource` | `{uri, kind?, contextPath?, method?, applicationContext?}` | `{kind, source, path, titleByteOffset, resource, available, types, properties}` |

`engine` is `twig` or `qiq`. A relative Qiq name requires `contextPath`. The ALPS
offset is a byte offset in the saved JSON profile; positional standard LSP methods
continue to use UTF-16 line/character positions.

Schema description, lookup, comparison, coverage and diagnostics accept an optional
`applicationContext` for directory selection. Explicit attribute filenames use the
source-composed `json_schema_dir` / `json_validate_dir` bindings, with the same
install/override precedence as DI lookup. `directorySelection` reports relative
paths, module origins, context discovery coverage, the Composer-root `appDir`
assumption and provisional composition. No PHP application code is executed.
Without a context, saved entry points supply candidates (at most 20 contexts).
If no entry point is found, only AppModule is inspected and this scope is reported.
Different directories stay ambiguous. With incomplete discovery, an agreed configured
directory remains usable with `provisional: true` and `contextDiscoveryComplete: false`.
`contextDiscovery` reports discovered/evaluated counts, limits and unresolved entry points.
Dynamic, empty, relative or conflicting incomplete settings remain unsupported.
No configuration at all retains convention discovery, explicitly labelled as such.
Resource descriptions put directory evidence in `schemasCoverage.directorySelections`;
inline `directorySelection.ref` resolves within that response. A definition groups candidates
with identical status, directory and origin into `candidateGroups[].applicationContexts`.
Counts and provisional/completeness flags remain inline. Schema lookup keeps full candidates.
`contract_schema_unresolved` in diagnostic `skippedChecks` means contract comparison
could not fully inspect an explicit schema; zero diagnostics does not mean it was checked.

Every request that takes a Resource URI (`bear/resource/resolve`, `describe`, `attributes`,
`incomingRelations`, `references`, `followLinks`, `bear/contract/compare`, `bear/schema/forResource`,
`describeForResource` and `bear/template/forResource`) finds the Resource by BEAR's class convention.
With `applicationContext`, `coverage.uriResolution` says whether that context uses the same rule:

- `standard`: BEAR.Resource's own rule applies. It looks for the class at the URI exactly, so a Resource
  with `resolvedVia: heuristic` is not what this context would find at that URI.
- `application_defined`: the application binds its own `SchemeCollectionInterface` or `FactoryInterface`,
  which may rewrite a URI. `replacedBy[]` gives `type`, `name`, `target`, `module`, `path` and `line` of each
  binding. That PHP is neither run nor imitated, so the Resource found, or not found, is an estimate.
- `unknown`: the modules do not say; `reason` is `context_module_not_found`, `scheme_collection_not_bound`,
  `binding_target_unknown`, `app_module_not_found`, `project_not_found` or `invalid_context_name`.

`provisional: true` means some module code could not be read, so a replacement may be missing from the answer.
The `uriResolutionContext` capability of `bear/project/info` says that the extension gives this report.
The report is attached to `not_found` as well, and never changes which Resource is found. For
`bear/template/forResource` the context also selects the Qiq template directory, as in `describe`.

AOP `detail` accepts `compact` (default), `full`, or `shared`. Shared output replaces
an item's `chain` with `chainId`, resolved through that page's `chains` dictionary.
Chain order and duplicate interceptors remain meaningful. Each page contains every
referenced definition, and dictionary bytes count toward its item budget.
`includeUnknowns: true` restores unresolved details independently of `detail`;
counts and summaries are always present. Follow `nextOffset` while `truncated` is true.

A missing exact SQL identifier retains `not_found` and may provide full IDs in
`candidates`. `coverage.suggestionScan` reports scanned entries, candidate count,
limits, truncation and read failures. Its `complete` flag applies only to this
basename suggestion search; directory symlinks are not traversed.

For `bear/resource/describe`, `relationsOut` contains only declarative `#[Link]` and
`#[Embed]` relations. `referencesOut` contains direct static Resource client calls
such as `$this->resource->get('app://self/user')`, including their call, source method,
target method, source range, and confidence. Relations carry the attribute's start as
`byteOffset`, Resource calls a `byteRange`; both also carry the 1-based `line` of that start.
The same applies to `bear/resource/incomingRelations` items. Dynamic URIs and differently named client
properties are not inferred. `relationsOutCoverage` and `referencesOutCoverage` state
these boundaries explicitly, so an empty list does not claim that the Resource has no
runtime dependencies.

A `#[Link]` or `#[Embed]` whose target is not a literal URI is not left out silently.
`relationsOutCoverage.unresolved` lists it with `kind`, `rel`, `sourceMethod`, the
`argument` (`src` or `href`, or `rel`: see below), a `reason`, the source `expression` cut to 200 characters,
`sourcePath`, `byteOffset` and `line`; `unresolvedTotal` counts them. The reason is
`not_literal` for an expression that cannot be evaluated, such as `$base . '/item{?id}'` or a global
constant (`detail` says what stopped it, as described below), `missing` when there is
no target argument (no `expression` then), and `invalid_uri` for a string that is not a
Resource URI or climbs out with `..`. A `rel` that is not a string literal is evaluated like the target; one
that cannot be read (`argument: "rel"`, `rel: ""`, `detail` as below) makes the attribute an unresolved relation
with no target either, because a relation that cannot be named is no relation with an empty `rel`. A `rel` that is
absent stays `""`. An unresolved embed still counts in `embedReplacements`, whose `rels` leaves an unreadable `rel`
out. `bear/resource/incomingRelations` and `relationsIn` return the same items
from every scanned Resource, because any of them may point at the target: `total` is then a
lower bound. They return at most `limit` items, with `unresolvedTotal` and `unresolvedTruncated`.

For `bear/template/forResource`, `searched` contains workspace-relative convention
paths in the order actually checked. A missing Resource has no successful `data`; an
existing Resource without a template has `status: not_found`, no successful `data`,
and a `partial` object with the Resource, no resolved template path, the complete
searched path list, and saved-file provenance for the Resource. Null members are
omitted on the stdio wire. Missing paths are descriptive candidates and are not
reported as file provenance.

The Qiq directory, for `bear/template/forResource` and `bear/template/resolve` alike, is the
one BEAR.QiqModule is constructed with (`new QiqModule(dirname(__DIR__, 2) . '/templates')`),
read from the `qiq_template_dir` binding of every application context that installs Qiq,
without running any module. When every such context binds the same directory inside the
workspace, that directory is searched. When no context binds it, or BEAR.QiqModule is not
installed, BEAR's convention `var/qiq/template` is searched as before. When the directory is
computed at runtime (for example from `getenv()`), the contexts disagree, or a context's module
cannot be found, both requests return `unsupported` instead of searching the convention and
reporting `not_found`. As with the schema directories, an incomplete context discovery still uses
a directory every evaluated context agrees on.

Reading these directories, for Qiq and for the schemas alike, discovers and composes the
application's DI contexts, which takes seconds on a large application. The answer is therefore
kept for the life of the language server and reused while what it was read from is unchanged.
No file watcher is needed: before each reuse, the files that were read are checked with `stat()`
(by content hash when written within the same second) and the directories that were listed are
listed again. A changed file that cannot affect the context list (one that names no context,
requires no file from a call and calls no context forwarder, such as a saved Resource) is read on
its own and the list is kept; the composition reads no Resource file. Any other change discovers
or composes again.
The Resource-to-template mapping is BEAR.QiqModule's (`src/Resource/Page/Index.php` →
`Page/Index.php`); a custom `RenderInterface` that names templates differently is not detected.

ALPS description follows nested descriptors recursively and reports only explicit
relationships in the workspace-local profile: `contains`, a descriptor's local-fragment
`href`, and a transition's local-fragment `rt`. Each relation contains `sourceId`,
`targetId`, `sourceByteOffset`, `targetByteOffset`, and a `targetStatus` of `ok`,
`not_found`, or `ambiguous`. A missing `type` on an addressable descriptor is normalized
to the ALPS default `semantic`. External `href` and `rt` values remain visible as scalar
descriptor fields but are never fetched or converted into local relation edges. The
server does not infer a BEAR Resource relation from ALPS naming similarity or `rel`.
ALPS JSON and `apidoc.xml` input are each limited to 1 MiB and a structure depth of 64.
Optional descriptor scalar fields are absent from the serialized response when unspecified.

Normalized ALPS profiles and parsed Schema facts use bounded process-lifetime caches. The
saved file is still read and content-hashed for every query, so edits with unchanged size
and modification time cannot return stale semantic data. Parse errors are reused only while
the file content is unchanged.

Resource candidate inventory uses a separate bounded process-local index only when the LSP
client supports dynamic `workspace/didChangeWatchedFiles` registration and Phpactor file
events are enabled. PHP create/change/delete events and `textDocument/didSave` invalidate
the complete index; the Composer PSR-4 map is also part of each cache key. The same index is
shared by Resource list, incoming relation, project info, and Resource URI completion paths.
Standalone semantic callers and clients without watched-file support continue to rescan on
every query, so they cannot receive stale inventory merely because invalidation is unavailable.

Schema `kind` is `request` or `response`. Standard Hover recognizes explicit BEAR
`JsonSchema` file arguments only; convention lookup remains on `textDocument/typeDefinition`.
Resource convention lookup supports only
`response`; request schemas require the explicit name recorded by `#[JsonSchema(params: ...)]`.
Schema description returns sorted top-level properties with `required` and statically
declared `types`. It does not return raw JSON or expand `$ref`. JSON input is limited
to 1 MiB and a decode depth of 64; malformed or over-limit input returns `parse_error`.

Resource listing accepts `app` or `page` as `scheme`. `limit` defaults to 50 and
has a maximum of 200 per page; `offset` defaults to zero and reaches later pages in the
stable ordering. Duplicate URIs from different PSR-4 roots remain separate,
and results are ordered by URI, path, then FQN. The supported Phpactor version does
not expose a provider chain for `workspace/symbol`, so this identifier-based request
is kept separate instead of replacing Phpactor's PHP symbol search.

No BEAR provider is registered for `textDocument/documentSymbol` either. In the
supported Phpactor release, both document and workspace symbol methods have a single
provider/handler and no extension composition chain. Replacing them would discard
Phpactor's native behavior. Document symbols include class members from the requested
saved file. Phpactor's workspace-symbol provider, however, maps only indexed class,
function, and constant records; it does not map member records such as methods, and
its index freshness is separate from saved-file freshness. BEAR identifiers retain
their structure through the read-only custom queries. Route names and URIs are not
emitted as fake PHP symbols. This decision should be revisited if Phpactor exposes
composable providers.

Resource description reports public `on*` methods, declared parameter types, and
statically resolvable method-level `BEAR\\Resource\\Annotation\\Link` and `Embed`
relations. `relationsIn` contains the bounded incoming relation set with `available`,
`items`, `total`, and `truncated`. It is unavailable for an ambiguous Resource URI;
the server does not claim that a URI-only relation belongs to one physical candidate.
Dynamic target expressions and invalid resource URIs are not guessed.

`Link` and `Embed` arguments are read by name and by position. BEAR.Resource 1.36 removed the
leading `array $values` parameter of both attributes, so the same positional call means
different things before and after it. Without running PHP the installed version is unknown, so
each attribute is read as one layout, decided from its syntax alone. When the first unnamed
argument is an array literal, a `values:` argument is named, or an `Embed` has three unnamed
arguments, it is read as the layout before 1.36: `rel`, `src` or `href`, and `method` are the
unnamed arguments 1, 2 and 3, and a string key of the `$values` array (`rel`, `src`, `href`,
`method`) wins over them. Every other attribute is read as the 1.36+ layout, where they are the
unnamed arguments 0, 1 and 2, so a class constant or other expression as the first argument is
read as 1.36+. Named arguments are read in both layouts. If the `$values` array cannot be read
completely (a spread, a key that is not a literal, or `values:` that is not an array literal),
the arguments it might supply are reported as unresolved instead of guessed.

Resource attribute facts are deliberately allowlisted. The current set is `Alps`,
`Cacheable`, `CacheableResponse`, `DependsOn`, `DonutCache`, `HttpCache`, `NoHttpCache`,
`Purge`, `PurgeAll`, `Refresh`, `RefreshCache`, `Embed`, `JsonSchema`, and `Link`, matched by fully
qualified class name. These are declarations as written, not a statement that they take
effect: a `Purge` on a method that is not a write method, or a `DependsOn` on a class, is
reported like any other but has no effect in BEAR.QueryRepository 1.21. Which cache entries a
write invalidates is not decided here; ask `qr-graph impact --json` of
`bear/query-repository-graph` for that. Class-level
attributes and attributes on public Resource `on*` methods are returned with target,
method name, FQN, saved-file byte range, and source-order arguments. Static strings,
numbers, booleans, and `null` are typed explicitly; a `null` literal arrives as
`{type: "null"}` with no `value`. Expressions, constants, calls, and over-limit strings
are returned as `{type: "dynamic"}` with no `value` rather than guessed. The one exception is the argument that
names a URI (`src`, `href` or `uri`), written as an expression of constants: it stays `dynamic` and also carries
`evaluated` (the string it evaluates to), `detail` (why it could not be evaluated) and the `expression` it was read
from, as described below. Application PHP is never loaded or executed.

Both attribute requests return `argumentPolicy: {source: "explicit_only",
constructorDefaultsExpanded: false}`. An omitted argument therefore means only that it
was absent from attribute syntax; it does not prove that the parameter has no default.
Expanding defaults safely would require version-aware static parsing of the installed
attribute class, not a hardcoded framework value or PHP execution.

`bear/resource/attributeIndex` applies the same `scheme`, `prefix`, `limit`, and `offset`
bounds as Resource listing. Every selected Resource has its own `status` and `attributes`.
The outer result therefore remains `ok` when one selected file becomes malformed;
that item reports `parse_error` while facts proven from the other saved files remain
available. This partial-result model is intended for workspace audits and AI clients
that need evidence rather than an all-or-nothing text search.

Methods follow PHP, not only the class's own text. A Resource that does not redeclare an `on*` method (names
compare without regard to letter case) has the one its nearest parent declares, with that method's attributes and
`#[Link]` / `#[Embed]` relations. The parents are read from saved files up to `BEAR\\Resource\\ResourceObject`; a
class is found through the project's `composer.json` PSR-4 map (every matching prefix, the longest first, so a
test prefix that shadows a source directory falls through when it lacks the file) and then through the maps
Composer generated, `vendor/composer/autoload_classmap.php` and `autoload_psr4.php`, which are read as text and
never included. Every method, attribute and relation says where it is written (`sourcePath` or `file`,
`declaringClass`, `line`; a relation also `byteOffset`): for an inherited one that is the parent's file and the
offset in it, while `sourceUri` is the Resource. A path-only `src` resolves under the Resource's scheme, and
`self::` and `parent::` in a parent's attribute mean the parent, as they do in PHP. Class attributes are the
class's own: PHP's reflection and qr-graph do not inherit them. `#[DependsOn]` is read on every `onGet()` up the
chain, as BEAR.QueryRepository unions it (`DependsOnTemplates`) and qr-graph lists it: the ones on an `onGet()`
the Resource overrides have `origin: "overridden"`. qr-graph lists any public method whose name starts with `on`;
this extension lists the `on` + capital letter ones BEAR.Resource calls, so such a method can be a finding of the
parity check and is not read here.

What cannot be read is said and never inferred. When a parent (other than `ResourceObject`) has no file, a trait
cannot be read, a trait declares an `on*` method (it replaces an inherited one and is not read), or a `use` has an
adaptation block (`use T { helper as onGet; }`, `insteadof`: the alias can give a method of the trait the name of a
Resource method, so the block is not read and its trait, which declares no `on*` method itself, is the `name`),
`describe` returns `methodsIncomplete: {reason, name}` with `reason` `parent_not_read`, `trait_not_read`,
`trait_declares_resource_method` or `trait_adaptation`: a method that is not listed may still exist. A trait without
`on*` methods that is used without an adaptation block, such as an injection trait, is not a reason. The class names
that were not found are looked up again when the result is reused.

`rel`, `src` and `href` of `#[Embed]` and `#[Link]`, `uri` of `#[DependsOn]`, `#[Refresh]` and `#[Purge]`, and the
parts of a layout may be written as an expression of constants and are then evaluated without running anything:
strings (single-quoted, or double-quoted without escapes and interpolation), decimal integers, `.`, `+` on arrays
(the left side wins, in its order), array literals with string keys, parentheses, and `self::X`, `parent::X` and
`Fqcn::X` for a constant of a readable class, looked up in the class, its parents and the traits it uses. `self::`
is the class that writes the attribute, so a child that redeclares a constant does not change what its parent's
attribute reads, and the Resource and its parents are read from the files the chain was read from (a class of the same
name in another autoload directory, such as a fake under `autoload-dev`, is not looked up for them). An evaluated relation has `resolvedFrom: "constant_expression"` and `template`, the evaluated
text with its `{?id}`; the attribute argument stays `{type: "dynamic"}` as written and gains `evaluated: {value,
resolvedFrom}` and the `expression` it was read from. Refused, with `detail` (`reason: about`) on the
unresolved relation (`relationsOutCoverage.unresolved`) and on the argument: floats, booleans, `null`, `::class`,
enum cases, global constants, `static::`, `$class::`, calls, `new`, interpolated or escaped strings, a constant
of an interface or of a trait, a private or protected one that is not visible from where it is read, a cycle or
a depth over 16, and any constant in a class that cannot be read (`constant_not_read: Acme\\Routes::STOCK`; a
class that is not installed is such a class). `detail` words: `unsupported_expression`, `unsupported_string`,
`unsupported_number`, `unsupported_operator`, `unsupported_array_key`, `constant_not_read`, `constant_not_found`,
`constant_not_visible`, `constant_in_trait`, `trait_not_read`, `constant_cycle`, `depth_limit`,
`expression_too_large`, `not_a_string` and `evaluated_not_a_resource_uri`.

A layout is a class attribute (the Resource's own) whose class extends `BEAR\\Resource\\Annotation\\AbstractResourceLayout`,
directly or through other classes. `describe` and `attributes` return it as `layout`: `name`, `class`,
`sourcePath` and `line` of the layout class, the `attribute` that declares it in the Resource class, `parts`
(`rel`, `targetUri`, `template`, and where the entry is written: `sourcePath`, `byteRange`, `line`,
`declaringClass`), `embedDeclaredIn` (the class whose `EMBED` the parts come from: `EMBED` is looked up in the layout
class and its parents) and `problems`; `attributeIndex` returns it without `parts` (`partCount`). Each part is
also a relation of `onGet` in `relationsOut` and `incomingRelations` with `origin: "layout"` and the layout's file
as `sourcePath`, because `onGet()` embeds it as an `#[Embed]`. A layout is bound to `onGet()`, as in qr-graph:
`appliesToOnGet` is `true` when the Resource has one (an inherited one counts), `false` when the class chain was
read completely and has none (the layout embeds nothing, and has no relations or problems), and `"unknown"` when
no `onGet()` was found in a chain that could not be read completely (see `methodsIncomplete`; no relations).
`problems` are what BEAR.Resource throws when `onGet()` runs and qr-graph when it dumps, reported and not thrown:
`multiple_layouts` (`detail` lists the classes; the facts are the first's, and no part is embedded),
`no_own_embed` (no class up to `AbstractResourceLayout` declares `EMBED`) and `rel_in_layout_and_method` (`detail`
is the `rel` that a part and an `#[Embed]` of the effective `onGet()`, inherited ones included, both declare). An
`EMBED` that cannot be evaluated gives `embedUnresolved` (a `detail`) and an unresolved relation with `origin:
"layout"` and `argument: "EMBED"`; a part that is not a resource URI has `detail` and no `targetUri`. Whether an
attribute is a layout is known only by reading its class: an attribute whose class (or a parent of it) cannot be
read is listed in `classAttributesNotRead`, never taken for "not a layout". The attributes this extension reads
itself (the allowlist above) and PHP's own are not looked up. `bear/project/diagnostics` reports a missing
target of a part once, at its entry in the layout's file, however many Resources use the layout.
`rel_in_layout_and_method` compares the `rel` of each `#[Embed]` as evaluated, so one written as a constant is
seen; an `#[Embed]` whose `rel` cannot be read (an unresolved relation with `argument: "rel"`) is not compared.

`bear/contract/compare` compares exact name presence and deliberately does not claim
type compatibility, semantic equivalence, or behavioral compatibility. For
`schemaKind: "request"`, the Resource surface is the selected public `on*` method's
parameter names, the Schema surface is the static `#[JsonSchema(params: ...)]` file,
and the ALPS surface is the selected operation descriptor's contained descriptor IDs.
The ALPS descriptor defaults to the method/class `#[Alps(...)]` value and can be
overridden explicitly with `descriptorId`.

For `schemaKind: "response"`, the Schema surface is an explicit response Schema or
the Resource convention Schema. If the ALPS operation has a local `rt`, its target
representation's contained descriptor IDs form the ALPS surface. The Resource surface
is `ok` only when saved source proves an exact top-level body shape: the method must
assign a literal-key array to `$this->body`, may then add literal keys, and may return
`$this`. Early-exit guards are allowed: an `if` without `else` or `elseif` whose block ends
in `return $this;` or `return;`, may assign one literal-key array to the body, and has no
`$this` method call or `$this->body` use in its condition. Other `if`, `foreach`, `for`, `while`,
`do`, `switch` and `try` statements are stepped over when they can neither change the body nor
leave the method part way: they contain no `$this->body`, no `$this` method call, and, outside
closures, arrow functions and anonymous classes, no `return`, `throw`, `exit`, `yield` or `goto`.
Building a local list in a loop before the assignment is the common case. The names describe the
path that reaches the end of the method, and contract comparison uses that path. A `$this` helper call is allowed inside
the right-hand side of the full assignment, because it runs before the body is written; as a
statement or in a key addition it stays `unsupported`, like other conditional control flow,
dynamic keys or assignments, and unsupported body uses. Application PHP is never loaded or
executed.

Each `bear/resource/describe` method reports the same evidence as
`responseBody: {status, names, reason}`. A complete shape has status `ok`, sorted names,
and no `reason`. When guards return early, `earlyExits` lists each one with its 1-based
`line`, whether it assigns the body (`bodyAssigned`), and the `names` the body has there;
`names` is absent when the body at that point is not known (for example before the full assignment,
when only `#[Embed]` or the caller decided it). In a method with `#[Embed]`,
`embedReplacements` lists full body assignments with `line`, `earlyExit` and the `rels` they
drop, matching the diagnostics above. Unsupported shapes have no names and a stable reason such as
`no_complete_body_assignment`, `complex_control_flow`, `dynamic_body_assignment`, or
`dynamic_body_key`. These are exact observations of explicit method-body construction,
not a claim about runtime interceptors or semantic/type compatibility.

When the Resource class's own docblock declares the body (`@property`, `@property-read`, or their
`@phpstan-` / `@psalm-` forms, prefixed tags first), the description adds `declaredBody: {source:
"docblock", tag, line, status, reason, variants, typesResolved: false}`. Each union member is one
variant: an array shape with string keys becomes `{keys[{name, type, optional}], open?}` (`open`
for `array{a: int, ...}`), anything else becomes `{type}`. Types are the docblock text on one line;
class names are not resolved, and parents and traits are not read. A tag the docblock parser
cannot read has status `unsupported` and reason `unreadable_docblock`. The declaration never
changes `names` or `status`: it is what the author wrote, not what the code was shown to produce.
Where both are known, `responseBody.declaredVariant` (for the end of the method) and each
`earlyExits[].declaredVariant` give the index of the first array-shape variant whose keys fit the
proven names (every required key present, no extra name unless the shape is open), or `"none"`
when none does, which usually means the docblock is out of date. The member is absent when there is
nothing to compare.

Inside the language server, a method whose shape is `ok` also gets `responseBody.inferredTypes:
{source: "phpactor", items}`, with one item per name for the value last written to it on the path
that reaches the end: `{name, type, kind, classes}`. `type` is what Phpactor's type inference gives
for that expression in the saved file (`<missing>` when it gives nothing); for a plain assignment
in the value position (`'id' => $id = $this->save($x)`) it is the type of the right-hand side.
A value that reads a variable an earlier loop writes (assigns, appends to, increments, binds in
`foreach`, captures by reference, or passes to a call) is `<missing>` and `unknown`: Phpactor types
a loop's writes as if the loop ran exactly once, so `$list = []; foreach (…) { $list[] = …; }`
would claim a one-element array.
`kind` sorts the outer type, ignoring null, into `scalar`, `array`, `iterable` (declared `iterable`,
which may be an array or a Traversable, such as a query that returns `iterable<mixed>`), `object`,
`null`, `union` (more than one of these), or `unknown` (when any part is unknown). `classes` lists
every class the type mentions, including array element types, nullable and union members and generic arguments, so a list of entities or a
pager shows up even where `kind` is `array`. This is an inference, not a proof: it can be narrower
or wider than what runs (`$deleted === 1` is inferred as `true`), and it is reported apart from the
proven `names` and from `declaredBody`. Keys that only `#[Embed]` places and the bodies of early
exits have no value expression here and are not inferred. The types depend on other files, so they
are computed on every describe rather than cached with the Resource. The first value that calls a
PHP built-in function after the server starts loads Phpactor's function stubs once, which took
about 5 seconds on BEAR.Kata. Direct in-process handler calls without Phpactor leave the member out.

Every surface independently reports `status`, `subject`, and sorted `names`. The
`comparison` member is absent until at least two surfaces are `ok`; otherwise it
contains the compared sources, intersection, names exclusive to one surface, and a
lossless per-name presence list. These are saved-file observations only. A matching
name is not evidence that types, constraints, or meanings match.

`bear/resource/followLinks` follows a `#link=` URI chain, as BEAR.Resource's `LinkType` reads it,
without running the application: which `#[Link]` each hop uses, where it lands, and where it would
break (`LinkRelException`, a target without the method, a Location that is not a path). `uri` is
`page://self/#link=self:goContactForm,self:doSubmitContact{?form*}`. `method` (default `get`, any
of get, post, put, patch, delete, head, options; otherwise `invalid_input`) is the root request's
method. `linker` is `default`, `declared`, or omitted for both; any other value is `invalid_input`.

The fragment must match `LinkType`'s grammar as a whole: `link=L(,L)*` with
`L = (self|new|crawl):rel[?query]`, and a crawl link takes no query. The URI is read as the
URI template (RFC 6570) that source code and tests write before it is expanded: a `{?a,b*}` or
`{&a}` expression in a link's query position is accepted and its variable names become that link's
`templateQuery` (commas split links only outside braces), and a template before the fragment
(`page://self/product{?code}#link=...`) stays in the root URI. A literal query is parsed with
`parse_str` into `query`. A fragment that does not fit (`#link=`, `self:`, a trailing comma, a crawl
with a query, an unknown type) is not a hop failure: the request answers
`status: "ok"` with `data.status: "invalid_fragment"`, the `message` and the offending `segment`, and
no walk. A root that is not a resource, or is not found, uses the usual envelope status
(`invalid_input`, `not_found`, `ambiguous` with one candidate per root).

`walks.default` follows `BEAR\Resource\Linker`: every link is requested with GET; the next rel is
read from the `#[Link]` of `on{M}`, where `M` is the root method for the first link and `get`
after any `self` hop; `new` and `crawl` keep the current resource. `walks.declared` follows
`BEAR\Dev\DeclaredMethodLinker`, the linker a BeMart story test uses: each link is requested with the
method its `#[Link(method:)]` declares, and after every request, the root's included, a 303, or a 201
with a `Location`, is answered by the resource its Location path names, requested once with GET, and the
next rel is read from that `onGet`. `divergesAt` is the first hop where the two walks read the next rel
from a different place or reach a different status (`-1` when the root request already differs, `null`
when they agree); a different request method alone does not count.

Each walk is `{root, hops, end}`. A hop has `index` (0-based), `type`, `rel`, `query`, `templateQuery`,
`from {uri, method, file, declaredIn}` (the resource and `on*` method the rel is read from, the file
of the resource class and the file of the class that declares the method, which differ for an
inherited method; parent classes are read through the project's PSR-4 roots),
`link {rel, file, line, href, method, hrefVariables, contextSchemeAssumed?}` (the `#[Link]` used;
`href` as written; `hrefVariables[].source` is `query` and `templateQuery` for names the link
supplies, and `body` for names filled from the response body at run time, which is not checked; every
`file` is a workspace-relative path), `request {uri, method}`, `to {uri, file}`, `exits`, `next`,
`nextCandidates`, `inferred`, `status` and, for a non-`ok` status, `detail` and sometimes `reason`.
`exits` (declared walk only) describes the response of the request: `candidates[]` of
`{via: location|stay, uri, expression, file, line}` (an unreadable Location has `uri: null` and a
`reason`; `conditional` with `conditionalBecause`, `codeUnknown` and `redirectsAgain` are present when
true), `opaque[]` of `{call, file, line, paths?}` and `errorCodes[]` of `{code, expression, file, line}`.

`#[Link]` attributes are read as written: named or positional arguments, a missing `rel` is `''` (the
runtime default), and the old `#[Link(['rel' => ..., 'href' => ...])]` form reads the array keys. A
docblock `@Link` annotation is not read by the attribute linkers and not by this request either, so a
method whose docblock has one never answers `missing_rel` (`needs_runtime` with `annotationsNotRead`).
A relative href (`/path`) is answered differently by the two linkers: `BEAR\Resource\Linker` throws
`UriException`, reported as `unresolved_href` with `reason: relative_href` (the walk stops); the
declared linker prepends the `#[ContextScheme]`, assumed to be `page://self` and reported as
`link.contextSchemeAssumed`. The method a request reads is found through the class and its parents;
when a class between the resource and the declaring class uses a trait, a trait method may replace it, so
the hop is `needs_runtime` with `traitsNotRead: true`.

What the exits reader reads. It scans the method and the methods it calls as `$this->name()`, `self::`,
`static::` or `parent::` (depth 4, in the class and its parents) for `$this->code = ...` and for the
`Location` header: `$this->headers['Location']` in any letter case, a header name that is a class
constant named `LOCATION`, and `$this->headers = ['Location' => ...]`. The code and the Location are
paired across the whole scan, not per function. A Location is read from a string literal, a `.`
concatenation up to the first literal that holds a `?`, or `sprintf` with a literal format whose `?`
comes before the first `%`; the branches of a ternary count one exit each; anything else (a variable,
`$this->safeReturnTo($x)`, a path cut by a placeholder) is unresolved and keeps its expression. A write to
the headers it cannot read (a header name that is not a literal or a `LOCATION` constant, an array that is
not a literal, `+=`, `unset`, a reference) is reported as an unresolved exit with the reason
`unreadable_header_write`. A call that receives `$this`, `$this->code` or `$this->headers` and cannot be
read is `opaque`, and so is a call to a helper that a trait may replace; the string paths among its
arguments are listed as `paths` and appear in `nextCandidates` as `via: opaque_path`, never as a decision.

An exit is certain only when the code (303 or 201 as a literal or a `Code` constant) and the Location are
top-level statements of the same function, the function is the method or a helper the method calls as a
top-level statement, no earlier top-level statement of the method or of the callers can `return`, `throw`
or `exit`, neither is inside `if`, `switch`, a loop, `try`, `catch`, a ternary, `&&`, `||`, `??` or a
closure, and nothing else in the scan writes the code or the Location. Anything else is conditional, with
`conditionalBecause`: `branch`, `try`, `closure`, `earlier_exit`, `split_writes` (the code and the
Location are written in different functions, so the pairing cannot be read; the next rel is then never
guessed from the candidates), `other_writes` (the scan writes the code or the Location elsewhere too) or
`unreadable_code`. When the exits are
not certain, `stay` (the resource that answered) is a candidate too, next to the Location targets. A
Location whose target's GET may redirect again is flagged `redirectsAgain` (`mayRedirectAgain` on the
candidate) and leaves the answer open, because the runtime throws `LinkException` for a second redirect.

Choosing where the next rel is read. With one candidate and nothing left open, it is that candidate. With
several and a following `self` or `new` link (`crawl` links are skipped: they add to the body and read
from the same place), a single candidate that declares that rel is chosen and the hop is marked
`inferred: "next_rel"`; this assumes the chain is meant to succeed, and the runtime can still take the other
candidate. When no candidate declares the rel and every candidate is resolved, the next hop is
`missing_rel` among all of them (`from` is the first candidate, `fromCandidates` lists each with its
`declaredRels`); the first candidate is never taken as if it were the answer. With unresolved, opaque or
unreadable exits, or a candidate that cannot be read, the hop is `needs_runtime`. On the last link every
candidate is the end. `end` is `{status: ok|ambiguous|stopped, stoppedAt, reason, candidates, unresolved,
opaque}`: `ok` is exactly one candidate that nothing leaves open.

Hop `status` is `ok`; `missing_rel` (with `declaredRels`; the first `#[Link]` with the rel wins);
`unresolved_href` (the href is not a string literal, is empty, has a template in its path, is relative under
the default linker, or does not resolve to exactly one resource class; `reason` is `not_literal`, `no_href`,
`template_in_path` or `relative_href`); `no_method` (the target has no `on*` method for the request, such as
a POST-only resource under the default linker, which turns every link into a GET);
`redirect_without_location` (the response is certainly 303 and no Location is ever written: the declared
linker throws `LinkException`); `redirects_again` (every Location target answers its GET with another
redirect that is certain: `LinkException`); `not_followed` (a `crawl` link: the matching
`#[Link(crawl:)]` are listed as `matchingLinks`, nothing is walked, a crawl with no match does nothing at
run time); `needs_runtime` (the answer depends on the run, or a method may come from a trait that is not
read: `traitsNotRead: true` / `parentNotRead: true`, or from a docblock annotation:
`annotationsNotRead: true`); and `not_reached` (after a stop). A 303 whose Location may be missing, but not
on every path, is an unresolved exit with the reason `redirect_without_location`, not a stop. `errorCodes`
lists the literal 4xx/5xx codes a method may assign; at run time the chain stops at the first response
with a code of 400 or more, which a static walk cannot know. A link query of more than 1000
`&`-separated variables is `invalid_input` (`parse_str` would warn and truncate it).

`bear/resource/references` is the identifier-based counterpart for clients that have
a Resource URI but no open text document or LSP position. When a position is available,
clients should continue to use standard `textDocument/references`. Each returned static
reference contains `kind` (`resource_uri` or `route`), the original `identifier`, a
workspace-relative `path`, a content-only byte range, and the 1-based `line` where the range
starts. Equal URI text is included only
after resolving from that source file's project context to the same canonical Resource;
mini applications are not conflated. Results default to 50 items, accept at most 200,
and expose the complete `total` plus `truncated`. The standard positional request remains
unlimited and preserves Phpactor's reference-finder chain.
For a Link with a dynamic explicit method, `targetMethod` is absent; an omitted
method uses BEAR.Resource's `get` default. Relation byte offsets refer to the saved
PHP file. Incoming results default to 50 items and accept at most 200; the complete
current workspace Resource inventory is considered before `total` and `truncated`
are reported, whether it was rebuilt or safely reused from the watched index.
`templates` lists existing Qiq and Twig convention paths in deterministic engine
order. When the Qiq directory is known only at runtime (see `bear/template/forResource`),
the Qiq template is left out of `templates` and `templatesUnresolved: ["qiq"]` is added, so the
rest of the description still answers; the member is absent otherwise. `schemas` lists the convention response Schema when present and is empty when
the Resource has no matching Schema. Request Schema inference is not guessed because
it requires an explicit `#[JsonSchema(params: ...)]` declaration.

Parsed Resource facts are cached for the lifetime of the Language Server process.
The key includes canonical path, Resource identity, modification time, size, and a
content hash. Repeated queries avoid reparsing unchanged PHP while same-size edits in
the same timestamp tick still invalidate the entry. The cache never changes the
saved-file semantics of these requests.

The parent classes and traits a Resource's facts are read through are parsed once and shared by every
Resource that reads them: a bounded store (at most 128 files and 1 MiB of PHP text) holds each parse and
hands it out again only while the file's text is byte for byte the same as the one parsed.

Example JSON-RPC request:

```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "method": "bear/resource/resolve",
  "params": {
    "uri": "app://self/user",
    "contextPath": "src/Resource/App/Dashboard.php"
  }
}
```

From this repository, the same request can be checked against a real Phpactor
stdio process without an IDE:

```console
php tools/semantic-lsp-query.php /path/to/bear-project \
  bear/resource/resolve \
  '{"uri":"app://self/user","contextPath":"src/Resource/App/Dashboard.php"}'
```

The target project must already have Phpactor and this extension configured. Set
`PHPACTOR_BIN` if Phpactor is not available in the target project or this repository.

`bear/resource/attributeIndex` accepts `provenanceDetail: "full" | "summary"` (default full).
Summary leaves facts and pagination unchanged, empties `provenance`, and returns counts,
freshness and omission metadata in `coverage.provenance`. Counts describe evidence collected
for this response, not the total Resource inventory.

`bear/route/resolve` keeps route-name lookup by default. With `input: "path"`, `route` is a URL
path without host/query, and optional `httpMethod` filters static exact declarations in the
`aura.route.php` and `var/conf/aura.route.php`. Coverage includes searched/read files and
declaration, static-path and pattern counts. Multiple matches stay ambiguous; unknown definitions, modifiers
and patterns are reported in `coverage.routing`. No default URI fallback is attempted.
`complete` describes this bounded declaration scan, never runtime route completeness.
`canonicalUri` means class-convention identity, `routeUri` is derived from the declared name,
and `resource.uri` is the handler identifier used for source resolution. Heuristic resolution
and bootstrap rewriting are distinct: `resolvedVia` does not prove runtime routing.

`bear/template/forResource` accepts `includeDependencies: true` (default false).
For Twig, `data.dependencies` contains saved files, template edges and separate `resource(...)`
calls; supported tags are include, extends, embed, use, import, and from. Static include()
and source() references are recognized (source() reads raw text, so its contents are not traversed).
Condition metadata is source-local: caller conditions, macro invocation and inheritance are not
evaluated. A false conditional flag never proves rendering. Dynamic expressions, missing files,
cycles and limits make `complete` false. Even true completeness refers only to supported source
references, not runtime behavior; Resource expansion and Qiq dependency graphs are unsupported.
Limits: 100 files, depth 20, 1,000 edges including Resource calls, 256 KiB/file, 2 MiB total.

Path lookup groups uncertainty reasons in `coverage.routing.unresolvedReasons` and reports
`unresolvedCount`. A single successful match omits individual unrelated entries, explicitly
counted by `unresolvedOmitted`; unsuccessful or ambiguous lookups retain the details.
A chained route modifier and its declaration share one explanation.

Dependency edges report `ignoreMissing: true` only for an explicit supported tag option.
The field is otherwise omitted; omission does not assert false, and function options are not evaluated.
