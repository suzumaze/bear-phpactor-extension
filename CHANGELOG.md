# Changelog

All notable changes to this project are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.3.16] - 2026-12-23

- `bear/resource/describe` is fast from the second call on in applications with more than 2,000 PHP files. The
  directory bindings were kept only when the context discovery had read every file, so a large application
  discovered and composed its contexts on every call. A discovery that stopped at the limit is now kept too, and
  reused while the files it read and the directories it listed are the same; adding or removing one of those files
  discovers again.
- `bear/resource/followLinks` follows an `href` with a template in its query value, such as
  `app://self/author?id={authorId}`. It stopped there with `unresolved_href` (`template_in_path`), although the template
  is not in the path and the linker follows it at run time. A template in the path (`app://self/author/{id}`) still stops.
- `bear/resource/describe` with `applicationContext` finds the Qiq template through that context alone. The context
  was used for the JSON Schema directories only. A context that does not install Qiq still falls back to all contexts.
- Every request that takes a Resource URI accepts `applicationContext` (new for `bear/resource/resolve`,
  `attributes`, `incomingRelations`, `references`, `followLinks` and `bear/template/forResource`) and then reports in
  `coverage.uriResolution` whether that context finds Resources by BEAR's own rule. An application can bind its own
  `SchemeCollectionInterface` or `FactoryInterface` and rewrite a URI in PHP; that PHP is neither run nor imitated, so
  the answer is `application_defined` with the file and line of the binding, and the Resource found is an estimate.
  Which Resource is found does not change, and answers without a context are the same as before.

## [0.3.15] - 2026-12-18

- New `tools/qr-graph-parity.php <app-root> <dump.jsonl>`: compares the extension's output with
  `qr-graph dump` (BEAR.QueryRepositoryGraph, `meta.version` 7) on the declarations both read: the set of
  resources (and that each listed URI resolves back to its class), request methods, `#[Cacheable]` (presence, and
  the arguments written by name), `#[CacheableResponse]`, `#[DonutCache]`, `#[HttpCache]` (presence), `#[Embed]`
  (rel, target, template), explicit `#[Refresh]` / `#[Purge]`, `#[DependsOn]`, `#[Link(rel: 'collection')]` and
  the layout (class, name and the ordered rel and target of each part). It prints one
  JSON line per disagreement and a summary with per-axis counts, what each count is a count of, the written
  arguments that could not be compared and the axes nobody exercised. No dependency on `qr-graph` is added; the
  tests use a hand-written dump.
- `#[Link]` and `#[Embed]` are read for both BEAR.Resource layouts. BEAR.Resource 1.36 removed the
  leading `array $values` parameter, so `#[Embed('author', 'app://self/author')]` put the URI into
  `rel` and reported `src` as missing. The layout is now decided per attribute from its syntax: a
  first unnamed argument that is an array literal, a `values:` argument, or an Embed with three
  unnamed arguments is read as before 1.36 (`rel`, `src`/`href` and `method` are arguments 1, 2
  and 3, and string keys of the array win), and everything else, including a class constant as the
  first argument, as 1.36+ (arguments 0, 1 and 2). Named arguments work in both. A `$values` array
  that cannot be read completely makes the arguments it might supply `unresolved` instead of
  guessed. The definition jump from an embedded template variable (`{{ author }}`) to the
  embedded template reads positional `#[Embed]` arguments too; it only read named ones before.
- `bear/resource/attributes` and `bear/resource/attributeIndex` also return `NoHttpCache` and
  `RefreshCache`, which BEAR.QueryRepository has had since 2018 and 2021 but the allowlist missed,
  `DependsOn` (1.20) and `PurgeAll` (1.21), matched by fully
  qualified class name. They are declarations as written:
  a `#[Purge]` on a method that is not a write method or a `#[DependsOn]` on a class is reported
  but has no effect in 1.21. Which cache entries a write invalidates is left to
  `qr-graph impact --json` of `bear/query-repository-graph`.
- A class whose parent is found under a shorter PSR-4 prefix is read again. The class lookup took only the
  single longest matching prefix of `composer.json`, so an `autoload-dev` entry such as
  `App\Resource\Page\ => tests/Fake/Resource/Page` hid the real parent in `src/Resource/Page` (listed
  under `App\ => src/`), and a page extending it was not recognised as a Resource. Every matching prefix is
  tried, longest first, and the first existing file wins, as Composer's autoloader does; a file found for a
  parent has to declare that class.
- Each attribute of `bear/resource/attributes` and `bear/resource/attributeIndex` now says where it is written:
  `file` (workspace-relative), `line` and `declaringClass`; the `byteRange` is an offset in that `file`. A
  relation of `bear/resource/describe` (`relationsOut`, `relationsOutCoverage.unresolved`) carries its
  `declaringClass` next to the `sourcePath` and `byteOffset` it already had. Both are the Resource's own file and
  class until the Resource inherits methods (see below). `tools/qr-graph-parity.php` pairs an `#[Embed]` or
  `#[Link]` with its relation by file and offset, no longer by offset alone.
- A Resource that does not redeclare an `on*` method now has its parent's, as PHP calls it. The facts of a
  class read every parent up to `BEAR\Resource\ResourceObject` through the project's PSR-4 map, and take each
  public `on[A-Z]*` method once, from the class nearest the Resource (method names compare without regard to
  case, so `onGET()` overrides `onGet()`). Its `#[Embed]`, `#[Link]`, `#[Refresh]`, `#[Purge]`,
  `#[CacheableResponse]`, `#[JsonSchema]` and the rest are read from that declaration only: an overriding
  method hides the parent's. The Resource is the source of its relations (a path-only `src` takes its scheme), while
  `sourcePath`, `byteOffset`, `line`, `file` and `declaringClass` point into the parent's file, which is also
  listed in `provenance` and watched by the cache: editing a parent, or a parent that did not exist yet,
  refreshes the child. Class attributes are the Resource's own (reflection does not return a parent's), as are
  the `referencesOut` calls. `bear/resource/describe` gives each method its `sourcePath` and `declaringClass`.
  When the class chain cannot be read completely the reply says why in `methodsIncomplete`
  (`{reason, name}`: `parent_not_read`, `trait_not_read`, `trait_declares_resource_method`,
  `trait_adaptation`): methods the Resource inherits may be missing, and a trait that declares no `on*` method
  (an injection trait) does not count. Diagnostics report a problem in an inherited `#[Embed]` or `#[Link]` once, in the file that writes it.
- `#[DependsOn]` is read on every `onGet()` up the class chain, as `DependsOnTemplates` in BEAR.QueryRepository
  and qr-graph read it: a class that overrides `onGet()` still has its parents' dependencies. The effective
  `onGet()` keeps its own as ordinary attributes; each one on an `onGet()` it overrides is reported as a
  `DependsOn` attribute of method `onGet` with `origin: overridden` and its own `file` and `declaringClass`.
  A parent that cannot be read is not guessed at (see `methodsIncomplete`). The parity tool compares all of them
  on the `dependsOn` axis.
- A class, parent or trait of an installed package is found through the maps Composer generates, read as text
  and never run: `vendor/composer/autoload_classmap.php` (class name => file) and `autoload_psr4.php` (a prefix
  may have several directories, as `BEAR\Sunday\ => [src, src-deprecated]` has). The project's own
  `composer.json` PSR-4 is tried first, because it describes the sources as they are now while the classmap is a
  copy from the last `composer dump-autoload`; both are checked to stay inside the project. Before this, every
  Resource using an injection trait from `vendor` (`ResourceInject`, `AuraSqlInject`) reported
  `methodsIncomplete: trait_not_read`, although the trait declares no `on*` method.
- `use` aliases are matched without regard to case when a parent or a trait is named, as PHP does:
  `use setPath;` after `use Acme\Traits\SetPath;` is `Acme\Traits\SetPath`. The parser resolved it into the
  current namespace and the trait was reported as `trait_not_read`.
- `src` of `#[Embed]`, `href` of `#[Link]` and `uri` of `#[DependsOn]`, `#[Refresh]` and `#[Purge]` written as an
  expression of constants are evaluated without running anything, as qr-graph's reflection sees them: strings and
  integers, `.` and `+` (arrays: left wins), `[ ... ]` with string keys, parentheses, and `self::X`, `parent::X` or
  `Fqcn::X` for a constant of a readable class (its parents and `use`d traits are searched, the typed
  `const int N` too). `self::` and `parent::` are the class that writes the attribute, not the one that inherits
  it. An evaluated relation says `resolvedFrom: "constant_expression"` and `template` (the evaluated text, with
  its `{?id}`); the argument keeps `type: "dynamic"` and `value: null` as written, and adds `evaluated` and the
  `expression` it was read from. Nothing is guessed: a global or enum constant, a `static::` or `$class::` access,
  a call, an interpolated or escaped double-quoted string, a cycle, a private or protected constant read from
  outside and a class that cannot be read stay unresolved, now with `detail` (`reason: about`, such as
  `constant_not_read: Acme\Routes::STOCK`) on the unresolved relation and the argument. This brings the private
  test application's `embed` axis from 21 disagreements to none.
- Layouts. A class attribute whose class extends BEAR.Resource's `AbstractResourceLayout` (directly or through
  other classes) is read as the Resource's layout: `bear/resource/describe` and `bear/resource/attributes` return
  `layout` (`name`, `class`, the layout class's file and line, the `attribute` that declares it, `appliesToOnGet`,
  `parts` and `problems`) and `bear/resource/attributeIndex` returns it without the parts. Each entry of the layout's
  `EMBED` constant (found in the layout class or its parents, evaluated as an `#[Embed]` `src` is, `parent::EMBED +
  [...]` included) is also a relation of `onGet` with `origin: "layout"`, written in the layout's file, so that
  `bear/resource/incomingRelations` finds the pages that embed a resource through their layout. What BEAR.Resource
  rejects when `onGet()` runs is reported as a problem and not thrown: `multiple_layouts` (no part is embedded),
  `no_own_embed` (no class up to `AbstractResourceLayout` declares `EMBED`) and `rel_in_layout_and_method` (a part
  and an `#[Embed]` of the effective `onGet()`, inherited ones included, share a `rel`). Like qr-graph, a layout
  is bound to `onGet()`: `appliesToOnGet` is `false` when the class chain was read completely and has none (no
  relations, no problems) and `"unknown"` when it could not be read and none was found. A class attribute whose
  class (or a parent of it) could not be read is listed in `classAttributesNotRead`, never taken for "not a layout";
  the attributes the extension reads itself and PHP's own are not looked up. An `EMBED` that cannot be evaluated
  gives `embedUnresolved` and an unresolved relation with `origin: "layout"`, a part that is not a resource URI
  gives `detail`. `bear/project/diagnostics` reports a missing target of a layout part once, at the entry in the
  layout's file.
- `tools/qr-graph-parity.php` counts the `#[PurgeAll]` it finds under the summary's `notCompared.purgeAll`. qr-graph's
  dump has no field for it, so it is on no axis and is never a finding.
- A trait method aliased to a Resource method (`use GetTrait { helper as onGet; }`) was read as "no `onGet()`":
  the trait declares no `on*` method itself. A `use` with an adaptation block (`as`, `insteadof`) in the Resource,
  a parent or a trait now sets `methodsIncomplete: {reason: "trait_adaptation", name}` (the adapted trait), and a
  layout on such a class is `appliesToOnGet: "unknown"` instead of "not bound". The block itself is not read.
- A `rel` written as an expression of constants (`#[Embed(rel: self::REL, ...)]`, `#[Link(Rels::NEXT, ...)]`) is
  evaluated like `src`; it was read as `rel: ""`, so a layout part and an `#[Embed]` of the same `rel` did not
  collide (`rel_in_layout_and_method`). A `rel` that cannot be read is an unresolved relation with
  `argument: "rel"` (and no target), not a relation with an empty `rel`; the parity check counts such an embed or
  collection link as not comparable (`relNotLiteral`) and masks one dump entry for it.
- `self::X` (or `Resource::X`) in a Resource's attribute is read from the Resource's own file. The class was looked up
  again by name through PSR-4, so when `autoload-dev` maps the same namespace to a directory of fakes and both
  directories declare the class, the constant came from the fake's file. The Resource and the parents the chain was
  read through are answered from the files they were read from; other classes are still found through PSR-4.
- A cached result is refreshed when a parent, trait or constant holder it was read through now resolves to another
  file. Composer takes a file under a longer PSR-4 prefix first, so a file that appears under `autoload-dev`'s
  `App\Resource\Page\ => tests/Fake/...` becomes the parent while the file that was read stays as it is, which the
  file checks alone did not see. Each class name a result was read through is recorded with its file and looked up
  again before the result is reused (as the names that did not resolve already were).
- Reading the facts of a project parses each class file once while it is unchanged. The files a Resource is read
  through (its parents, the traits they use, the classes of the constants it evaluates) were parsed again by every
  Resource that shares them, so the cost grew with the number of Resources times the depth of the chain. They are now
  kept, bounded by the number of files and their total size, and used again only while the file's text is the
  same. The longest-prefix-first order of the PSR-4 maps of `composer.json` and `vendor/composer` is kept per file
  signature instead of being sorted on every lookup. The facts are the same; on a 590-Resource application the
  cold pass over every Resource went from about 2.5 s to about 2.1 s.

## [0.3.14] - 2026-12-03

- New request `bear/resource/followLinks`: given a `#link=` URI such as
  `page://self/#link=self:goContactForm,self:doSubmitContact{?form*}`, it follows the chain without
  running the application and says, for each hop, which `#[Link]` is used (file and line), where the
  request lands, where the next rel is read from, and where it would break: `missing_rel` with the
  rels the method declares, `no_method`, `unresolved_href`, `needs_runtime`. Both BEAR.Resource's
  default linker (every link is a GET) and BEAR.DevTools' `DeclaredMethodLinker` (each link uses the
  method its `#[Link]` declares and a 303, or a 201 with a Location, is followed once with GET) are
  walked in one call, with `divergesAt` where they part; `linker` returns only one. The URI is read
  as the URI template that source code writes (`{?form*}` in a link, `{?code}` before the fragment);
  a fragment `LinkType` would reject is reported as `invalid_fragment` on the request, not as a hop.
  The `#[Link]` of an inherited `on*` method is read from the parent class that declares it. The
  Location a method writes is read from a literal, a concatenation, `sprintf` or the branches of a
  ternary, through helper methods it calls; a call that receives `$this` or the code is `opaque` and
  never guessed. `bear/project/info` lists the capability `resourceLinkChain`.
  The walk says "certain" only when it read every write that could decide the redirect. The code and
  the Location are paired across the helpers a method calls (a code set in one function and a Location in
  another is a conditional exit), a whole `$this->headers = [...]`, `LOCATION` constants and header names
  in any case are read, and a header write it cannot read leaves the hop open. A redirect that is not on
  every path (after an early `return` or `throw`, in `try`, `if`, a loop, `switch` or a ternary) keeps the
  resource that answered as a candidate next to the Location target, and `conditionalBecause` says why.
  New hop statuses: `redirect_without_location` (a 303 with no Location anywhere, which makes the
  runtime throw `LinkException`) and `redirects_again` (the Location target redirects again). A relative
  `/path` href is `unresolved_href` with `reason: relative_href` under the default linker (the runtime
  throws `UriException`) and is resolved against `page://self` under the declared one
  (`link.contextSchemeAssumed`). `crawl` links no longer decide where the next rel is read, and when no
  candidate declares the rel the next hop is `missing_rel` among all candidates instead of reading the
  first. A method that a trait may replace, or whose docblock has an `@Link` annotation, is
  `needs_runtime` (`traitsNotRead`, `annotationsNotRead`) instead of `missing_rel`. A `#[Link]` without
  `rel` has rel `''`, and the `#[Link(['rel' => ...])]` form is read. A link query of more than 1000
  variables is `invalid_input`.
- A resource URI whose path ends with `/` is read as the `Index` resource there, as BEAR.Resource
  does: `page://self/` is `Page\Index` and `page://self/blog/` is `Page\Blog\Index`. Before, a root
  URI such as `page://self/` was not read as a resource at all, so jumps, links, references and
  `#[Link(href: 'page://self/')]` relations to it were missing, and `page://self/blog/` was read as
  `Page\Blog`. `app://self` without the slash is still not a resource URI. A slash followed by a
  template that expands into the path, such as `app://self/blog/{id}` or PHP's
  `"app://self/{$name}"`, still means the path goes on, so no `index` is added there. A literal that
  ends with `/` and is joined to more text, as in `'page://self/' . $name`, is only the first half
  of a URI: references and document links skip it.

## [0.3.13] - 2026-11-10

- `#[Link]` and `#[Embed]` whose target is not a literal URI, such as `src: self::BASE . '/item'`,
  are no longer dropped without a word. `bear/resource/describe` lists them in
  `relationsOutCoverage.unresolved` with the expression, the reason and the line, and counts them
  in `unresolvedTotal`. `bear/resource/incomingRelations` and `relationsIn` return the same items
  from the whole project, since any of them may point at the target, so `total` is a lower bound
  when `unresolvedTotal` is not 0. The `rel` of such an embed now counts in `embedReplacements`.

## [0.3.12] - 2026-11-08

- The response body shape steps over `if`, loop, `switch` and `try` statements that can neither
  change the body nor leave the method part way (no `$this->body`, no `$this` method call, and no
  `return`, `throw`, `exit`, `yield` or `goto` outside closures). A method that builds a local list
  in a `foreach` and then assigns `$this->body = ['list' => $list]` was `complex_control_flow`; its
  names are now proven.
- `responseBody.inferredTypes` reports a value as `unknown` when it reads a variable that an
  earlier loop writes, because Phpactor types the loop as if it ran exactly once.
- Qiq templates are found in the directory the application gives BEAR.QiqModule
  (`new QiqModule(dirname(__DIR__, 2) . '/templates')`), read from the DI modules without running
  them, instead of only in `var/qiq/template`. Before, an application that keeps its templates
  elsewhere got `not_found` from `bear/template/forResource` and `bear/template/resolve`, and an
  empty `templates` from `bear/resource/describe`, although the templates exist. A directory known
  only at runtime is `unsupported`, and `bear/resource/describe` reports it as
  `templatesUnresolved: ["qiq"]` instead of failing. Projects without BEAR.QiqModule are unchanged.
- The Qiq and JSON Schema directories are read once per language server and reused while the files
  they were read from are unchanged, checked by `stat()` before each reuse; no file watcher is
  needed. Saving a Resource keeps them. On BEAR.Kata, `bear/resource/describe` goes from about
  0.9 s to 0.2 s, because it no longer discovers and composes the contexts on every call.

## [0.3.11] - 2026-11-07

- `responseBody.inferredTypes` gets a new `kind`, `iterable`, for values declared `iterable`
  (for example a query interface returning `iterable<mixed>`): they may be an array or a
  Traversable, and were reported as `unknown` before. A plain assignment in the value position
  (`'id' => $id = $this->save($x)`) is now inferred from its right-hand side instead of
  `<missing>`.
- A union's `kind` is now taken from its members. Before, an array or iterable member was
  replaced by its element type, so `iterable<mixed>|array{}` was `unknown` instead of `union`.

## [0.3.10] - 2026-11-07

- `bear/resource/describe` adds `responseBody.inferredTypes` to methods whose body names are
  proven: for each name, Phpactor's inferred type of the value written last on the path that
  reaches the end, a coarse `kind` (`scalar`, `array`, `object`, `null`, `union` or `unknown`) and
  `classes`, every class the type mentions, nested ones included, so entities and pagers inside an
  array are visible. It is labelled `source: "phpactor"` and kept apart from the proven `names` and
  the docblock declaration, since inference can be narrower or wider than what runs. Computed on
  every describe; `#[Embed]`-only keys and early-exit bodies are not inferred.

- The semantic request documentation now describes what clients receive over stdio: Phpactor's
  serializer drops every null member, so members the handler leaves null are absent on the wire.
  This covers the body `reason` and early-exit `names` in `bear/resource/describe`, a dynamic
  Link's `targetMethod`, the `value` of `dynamic` and `null` attribute arguments, the contract
  `comparison`, DI `qualifier`, `scope`, `valueType` and a branch-dependent `selected.target`.
  Responses are unchanged; a stdio test pins the absence.

## [0.3.9] - 2026-11-05

- `bear/resource/describe` reads the body a Resource class declares in its own docblock
  (`@property array{...} $body`, also `-read` and the `@phpstan-` / `@psalm-` forms) and returns
  it as `declaredBody`, each union member a variant with its top-level keys, their types as written
  and whether they are optional. Where the code proves the names on a path, `declaredVariant`
  points at the variant they fit, or is `"none"` when none fits (a docblock that is out of date).
  The declaration is reported apart from the proven `names` and never changes them. Types are not
  resolved and parents and traits are not read; values built by helper methods without such a
  docblock are not covered. The docblock is parsed with `phpstan/phpdoc-parser`, now a dependency.

## [0.3.8] - 2026-11-03

- Response body names are found in methods that return early. An `if` without `else` whose
  block ends in `return $this;` (optionally after assigning one literal-key body) no longer makes
  the method `unsupported`; `names` describe the path that reaches the end, and `earlyExits` lists
  each guard with its line and the body there. A `$this` helper call inside the right-hand side of
  the full `$this->body = [...]` assignment is also accepted, since it runs before the body is
  written. Contract comparison and its diagnostics now cover these methods.

- Diagnostics report a full `$this->body = ...` assignment in a method with `#[Embed]`, which drops
  the embedded keys: `embed_body_replaced_on_early_exit` inside a block that leaves the method with
  `return` or `throw` (usually an intentional error body), `embed_body_replaced` everywhere else.
  Closures, arrow functions and anonymous classes are not counted. `bear/resource/describe` shows
  the same as `responseBody.embedReplacements`.

- Resource references, incoming relations, and the relations and Resource calls in a Resource
  description carry the 1-based `line` of their position next to the byte offset or range, so the
  place can be passed on to a person. Other byte positions (attribute ranges, schema titles, ALPS
  descriptors, DI declarations) are unchanged.

- Provenance for those three requests lists each file once without a byte range, since every item
  already carries its own position. Previously each item's position was repeated in provenance; for
  an incoming relation it appeared as a zero-length range at the attribute's start. On BEAR.Kata,
  `app://self/article` references with limit 5 shrink from 118 to 98 lines of JSON.

## [0.3.7] - 2026-10-31

- Binding lookup shows a binding whose `to()` or `toProvider()` target is chosen by a ternary with
  an unknown condition, such as `$provider === 'auth0' ? Auth0::class : Google::class`. The item is
  `branch_dependent`, lists both targets with the arm that selects each, and locates the condition
  by path and line together with the environment variable names it reads (never their values).
  Previously such a binding was left out, so an earlier binding for the same key was reported as
  the selection even though either arm replaces it. AOP applications report a Resource bound this
  way as `resource_binding_branch`.

## [0.3.6] - 2026-10-16

- Template dependency edges omit unverified `ignoreMissing` flags instead of reporting false
  for function options that were not interpreted.

- Twig dependency scanning recognizes expression-style short blocks without requiring an `endblock`,
  including short blocks inside embeds. Valid syntax no longer produces unbalanced-structure warnings.

- Successful URL-path lookups summarize unrelated unresolved declarations; failed lookups retain
  details. Chained route modifiers no longer duplicate explanations or look like conditionals.

- Resource template lookup offers `includeDependencies: true` for bounded Twig source-reference graphs.
  Edges retain local conditional contexts; Resource calls are separate. Dynamic/missing references,
  cycles, byte/file/depth/edge limits remain visible. This is not a runtime render trace.

- Route lookup supports opt-in exact URL-path declaration lookup with `input: "path"` and optional
  `httpMethod`. Patterns, conditional definitions and runtime rewrites are not guessed.

- Attribute index supports opt-in `provenanceDetail: "summary"`. Full evidence remains the default;
  summary retains response-evidence counts and freshness while omitting provenance entries.

## [0.3.5] - 2026-10-15

### Fixed

- Incomplete context discovery no longer hides explicit schemas when every evaluated
  context selects the same configured directory. Results are provisional and expose
  discovery counts and limits; comparison, coverage and diagnostics retain that uncertainty.
  Missing context modules, dynamic settings and conflicting incomplete candidates remain unresolved.

- Cross-tool regression fixtures cover URI aliases and schema selection in inventory,
  descriptions, references, lookup, and comparison. A response selector of `'0'` now
  uses the adjacent-file fallback, matching the interceptor's empty-string semantics.

- Resource schema discovery now shares method attribute selection across description, lookup,
  and contract comparison. Lookup accepts `method`; description covers request and response
  schemas and distinguishes explicit attributes, adjacent-file BC fallback, and convention-only
  discovery. These source facts do not prove runtime validation.
  Explicit selectors now use source-composed `json_schema_dir` / `json_validate_dir` bindings,
  including module constructor arguments, local aliases, named arguments and overrides.
  Description, schema lookup, comparison, coverage and diagnostics accept `applicationContext`.
  Without it, discovered contexts remain candidates (up to 20); absent entry points limit
  discovery to AppModule. Directory provenance, context coverage and provisional composition
  are reported. Dynamic, empty, relative or inaccessible settings never fall back to convention.

- Resource results retain the requested URI and expose a class-convention `canonicalUri`
  plus `resolvedVia`. Route results also expose `routeUri`; directory fallback is marked
  `heuristic`, without asserting runtime rewrite behavior.

- Missing exact SQL IDs now suggest full IDs with the same last segment, without selecting
  a candidate. Discovery inspects at most 5000 entries and returns at most 100 suggestions
  inside the SQL directory and workspace. The `coverage.suggestionScan` envelope reports
  scanned entries, candidate counts, both limits, truncation, and read failures; `complete`
  only means that this bounded, non-symlink-following suggestion search finished.

- AOP interceptor filters now distinguish names absent from known composed declarations
  from known interceptors with no matched methods, and suggest matching short class names.
  This does not assert that an unobserved class does not exist.

- Twig concatenated template expressions no longer produce missing-template diagnostics.
  Dynamic references are excluded from static navigation and reported in skipped checks.

### Changed

- Resource descriptions share schema directory evidence in `schemasCoverage.directorySelections`.
  Inline selections retain summaries and a `ref`; definitions group contexts only when their
  selected directory, status and origin agree. Lookup continues to expose full per-context candidates.

- AOP `detail: "shared"` emits a page-local `chains` dictionary and per-method `chainId`,
  preserving compact chain order and duplicates while avoiding repeated definitions.
  Existing compact and full layouts remain available; shared definitions count toward pagination.

- AOP applications now default to compact output: module traversal paths, matcher definitions,
  and unresolved details are omitted explicitly. Use `detail: "full"` and
  `includeUnknowns: true` for the previous detail level. Counts, chain order, and provisional
  status are retained. `nextOffset` and `truncatedBy` explain pagination.

## [0.3.4] - 2026-10-13

### Fixed

- `bear/app/contexts` now lists the production contexts of an application whose entry points
  pass the context to a bootstrap closure or class instead of calling `Injector::getInstance()`
  directly. Previously only the contexts in demo scripts and tests appeared: on public BEAR.Kata,
  `prod-hal-app`, `hal-app`, `html-hal-app` and `cli-html-hal-app` were missing, and the only hint
  was one unresolved `Injector::getInstance($context)` inside the bootstrap class. It follows
  `(require <path>)(...)`, `(new Class())(...)`, `(new Class())->method(...)`, `$closure(...)`
  and `Class::method(...)` into methods, closures and arrow functions that pass a parameter on
  as the context, through chains of them, and scans `bootstrap/` as well. The environment is not
  read; a context that comes only from an environment variable is still unresolved.
- A source file that is still being typed no longer makes the whole listing fail. A missing
  operand (`'a' ?? `, `$x ? 'a' : `, `()`) arrives from the parser as a token instead of an
  expression, and that raised a `TypeError` that aborted `bear/app/contexts` for every other
  file. The same went for a half-typed `require` path. Such an argument is now reported as
  unresolved and the rest of the scan continues.
- A forwarder whose callers were seen no longer lists its inner `Injector::getInstance($context)`
  under `unresolved`. A forwarder nobody calls in a followable form now lists it, including a
  single-`return` static wrapper that was skipped silently before.

### Changed

- `coverage.wrapperResolution` is now `positional-parameter-forwarders` (it was
  `static-positional-single-return-forwarders-only`), and `coverage.forwarderForms` lists the
  forms followed. A static method no longer has to be a single `return`; it must pass the
  parameter on unmodified and never assign or rebind it (`=`, `++`, `unset`, `foreach`,
  `global`, `static`, `catch`). A closure variable is followed only when the closure is the one
  and only thing written to it, so a self-referencing `use (&$closure)` is not followed.
- `(require <path>)(...)` is followed only for a `.php` file whose path has up to 17 concatenated pieces,
  and a required directory is never scanned.

## [0.3.3] - 2026-10-02

### Fixed

- Recognize the `AssistedInjectMatcher` source shipped in Ray.Di 2.23.1 as well as 2.20.0. Its
  method matching is unchanged, but its source differs, so an application on 2.23.1 left every
  `AssistedInjectModule` pointcut unresolved: each Resource method got two
  `matcher_or_interceptors_unresolved` unknowns, `bear/aop/applications` reported every result as
  `provisional`, and methods without interceptors were listed. A changed matcher source is still
  not recognized.

## [0.3.2] - 2026-09-30

### Added

- Accept `bindingsOffset` and `pointcutsOffset` in `bear/di/moduleDeclarations` so each list can
  be paged by its own returned count; either list may stop early at the page byte budget.

### Fixed

- Stop treating a helper's fallback `return` as certain after an unsupported statement such as
  `switch`, `while` or `try`, or after a `foreach` over an unknown collection, matching the
  existing handling of unknown `if` branches.
- Report `array_map()` and `array_filter()` callbacks given as `[$object, 'method']` arrays or
  user function names; only a missing callback or a built-in PHP function is treated as inert.
- Record an unknown branch inside an installed vendor helper at the Module call that consumes it,
  instead of marking the value reported while vendor internals are not listed.
- Mark a direct binding declaration `unresolved` with `binding_chain_retained` when its `Bind`
  is stored in a variable or property, since later statements may change its qualifier or target.

### Documentation

- State that composition targets the latest reviewed Ray.Di release (2.23.1) without reading the
  installed version, and describe the known Ray.Di 2.20 differences precisely.

## [0.3.1] - 2026-09-29

### Fixed

- Keep unknown branches in reachable workspace helpers and Module traits visible, and stop
  treating a later fallback return as certain after an unknown branch. Mark invoked closures
  and callbacks as unresolved instead of silently omitting their possible bindings.
- Match Ray.Aop's exact-attribute ordering rule when an attribute extends another attribute,
  and exclude magic and ArrayObject method names from `any()` method matches.
- Preserve delayed `Bind` qualifiers, literal leading backslashes in qualifier strings, and
  PHP string escapes across direct DI/AOP declaration inventories.

## [0.3.0] - 2026-09-29

### Fixed

- Resolve exact attribute catalog queries through a bounded Composer definition lookup before
  falling back to a full bounded scan, preserving read-boundary and incomplete-scan information.
- Resolve the complete ancestry of already-loaded internal PHP types without autoloading
  application classes. Attributes implementing an internal interface such as JsonSerializable
  no longer make unrelated AOP attribute comparisons unnecessarily unresolved.
- Read context from the second argument of BEAR.Package Injector and Compiler Bootstrap calls.
  Correct the Bootstrap class and replace invalid entry-point fixtures with actual API signatures;
  application names must not become context candidates.
  Discover positional calls through static single-return Injector wrappers, while keeping
  additional override Modules outside context-only composition.

### Added

- Statically match parameter attributes for the reviewed Ray.Di AssistedInjectMatcher
  implementation, gated by its normalized source fingerprint. Preserve unknowns for changed
  custom implementations, unreadable attribute ancestry and unsupported matcher uses.
- Explain AOP unknown occurrence counts separately from affected methods and registrations,
  including counts before and after result filters and bounded groups by declaration source.
- Add an optional isolated BEAR.Kata integration test comparing static AOP chains and DI
  selections with the installed Ray.Aop/Ray.Di implementations, plus a verification record.
- Add `bear/attribute/catalog` for available PHP attribute definitions, source docblocks,
  target flags, parameter signatures, and optional context-specific AOP condition references.
  Default argument values are omitted and unsupported consumers remain unknown.
- Add `bear/aop/applications` for source-matched Resource interceptor chains under an explicit
  context, with DI class replacements, declaration evidence, ordering-model metadata and
  unresolved conditions. This does not observe runtime execution or validate weaving.

- Discover saved entry-point context candidates with `bear/app/contexts`, including source
  locations and incomplete-scan metadata, without automatically choosing a context.
- Explain source-derived binding selections with `bear/di/bindingLookup`: exact type/qualifier
  filters, Resource/conflict filters, declaration sites, module import paths and local
  retained/discarded decisions. Unresolved composition makes selections provisional;
  instance values are never returned.

- Add `bear/di/container`, composing the Ray.Di container of one BEAR.Package context from
  saved application and vendor source without executing it. Bindings, owners, and
  bind/replace/keep/move counts follow Ray.Di 2.23 composition rules; runtime-only values
  and the branches depending on them are reported as unknowns with their location.
  The request accepts an explicit `environment` profile to decide environment branches.

- DI declaration facts now preserve qualifiers, providers, instances, constructor
  bindings, null and untargeted bindings, and explicit scope without executing Modules,
  following Ray.Di 2.x `Bind` signatures including named arguments. Instance bindings
  report a statically inferred `valueType`; unreadable or order-sensitive chains remain
  visible with specific reasons, and transport includes the new facts.

- Resource descriptions now separate declarative Link/Embed `relationsOut` from
  direct static Resource client `referencesOut`, with machine-readable coverage
  for both surfaces.

### Changed

- `bear/di/bindings` and `bear/aop/pointcuts` now discover saved-source module
  inheritance and accept an optional `applicationContext` scope without constructing
  the runtime DI container.
- Add `bear/di/moduleGraph`, exposing the context segments, workspace inheritance,
  static module edges, unresolved boundaries, and explicit non-runtime coverage behind
  context-scoped DI/AOP inventories.

### Fixed

- Keep DI classmap and directory discovery inside the workspace, including symlinked files.
- Preserve unknown DI branches through short-circuit and null-coalescing expressions,
  report unresolved helper-produced module installs and overrides, and leave optional
  extension availability unknown. Decode PHP string literals without losing namespace
  separators, and preserve nowdoc contents.

- DI and AOP inventories no longer report interpolated strings or heredocs, such as
  `annotatedWith("db_$env")`, as static names; they remain unresolved with a reason.

- Project and editor diagnostics now report missing Resource targets only for
  direct static calls through `$resource` or `$this->resource`. URI prefixes,
  exception arguments, assertions, and other URI-like data no longer become
  false `resource_reference_not_found` diagnostics.

## [0.2.0] - 2026-09-24

### Added

- A scheduled and manually runnable BEAR.Kata semantic regression job now checks a pinned
  474-site corpus for definition mismatches and 948 non-interference probes for false positives.
  The existing coverage and misfire tools gained opt-in CI gates without changing their default
  report-only behavior. The corpus is read as source only; its dependencies and application are
  never installed or executed.
- Saved-source Resource facts now expose exact top-level response names when a
  straight-line method assigns a literal-key array to `$this->body`. Response
  contract comparison includes that Resource surface only when completeness is
  statically proven; dynamic assignments and control flow remain reasoned
  `unsupported` results.
- A standard LSP diagnostic provider named `bear` now publishes warnings for
  statically broken Resource, Route, SQL, JSON Schema, ALPS, Twig, and Qiq
  references in the current editor buffer. It resolves against saved workspace
  targets without rescanning the whole project on every edit.
- `bear/di/bindings` and `bear/aop/pointcuts` now expose bounded saved-source
  declaration inventories for direct Ray.Di bindings and Ray.Aop interceptor
  matcher trees. Dynamic or unsupported forms are retained as reasoned unresolved
  items; the queries do not construct a container, evaluate pointcuts, or claim
  runtime precedence and weaving.

## [0.1.9] - 2026-09-24

### Changed

- The public `bear/*` contract now identifies itself as the unversioned
  `bear-semantic` protocol and advertises request names alongside capabilities.
  Contract evolution is additive; incompatible meanings receive new names instead
  of versioning the entire API. The deprecated `semanticApiVersion: 1` member remains
  available for compatibility with released clients.
- CI now installs the committed dependency lock for reproducible pull-request checks,
  while a separate scheduled and manually runnable job exercises the latest allowed
  dependencies.
- The English and Japanese READMEs now list every BEAR Semantic API request and the
  standalone verification tools.

### Fixed

- Recognize Twig whitespace-control syntax in template references, verbatim blocks,
  and Embed expressions.
- Resolve aliased Embed and JsonSchema attributes by their fully qualified names and
  ignore unrelated attributes with the same short names; all supported attribute
  scanners now share the same PHP name-resolution helper.
- Reuse already parsed Resource facts during project contract diagnostics instead of
  resolving and reading the same Resource again for each method.
- Refresh imported application package mappings after Composer metadata changes are
  reported through the LSP file-event listener.
- Allow valid filenames containing consecutive dots while applying canonical
  workspace-boundary checks consistently to Resource resolution.
- Preserve editor navigation to ImportApp packages installed as Composer path-repository
  symlinks, while keeping read-only Semantic API requests inside the workspace boundary.
- Accept an empty JSON object (`{}`) as parameters in the bundled semantic stdio client while
  continuing to reject JSON arrays.

## [0.1.8] - 2026-09-22

### Added

- `bear/project/contractCoverage` for bounded, saved-source-only JSON Schema and
  ALPS adoption coverage across Resource methods, distinguishing absent, dynamic,
  unresolved, available, and non-applicable contract surfaces without reporting
  optional gaps as project errors.

### Changed

- Project diagnostics and contract coverage now use stable offset pagination with a
  default 100-item page and an approximate serialized-byte budget; diagnostics still
  accepts its published 1–200 `limit` range, and contract coverage can select adoption
  gaps without losing the complete project summary.
- Project diagnostics skip Schema and ALPS reference checks when their convention roots
  are absent, reporting the omissions in `skippedChecks`; name-difference details
  include five sample names per surface alongside complete totals.
- Project diagnostics and contract coverage now scan the complete Resource inventory;
  their response page limits no longer discard Resources after the first 200.
- `bear/resource/list` and `bear/resource/attributeIndex` now accept `offset` and return
  it, so every Resource remains reachable through stable bounded pages.
- The included semantic stdio client now disables Phpactor auto-configuration so a
  read-only query cannot create or rewrite workspace configuration.

## [0.1.7] - 2026-09-20

### Added

- `bear/project/diagnostics` for a bounded, saved-source-only scan of statically
  provable Resource, Route, SQL, JSON Schema, ALPS, template, parse, relation, and
  contract inconsistencies across a project.
- Project diagnostics report Resource inventory truncation and skipped check kinds,
  preserve partial results when individual inputs are broken, and avoid duplicate
  diagnostics for Link and Embed targets.

### Changed

- `bear/template/forResource` now preserves the resolved Resource, ordered convention
  paths checked, and Resource provenance when the Resource exists but its template does
  not. The response remains `not_found` with no successful `data`; an optional `partial`
  member explains that narrower failure without changing the Semantic API v1 `data`
  contract. Null members remain omitted by Phpactor's stdio serializer.
- Resource attribute responses now expose an `argumentPolicy` that distinguishes
  explicit source arguments from constructor defaults, which are not expanded.

## [0.1.6] - 2026-09-17

### Added

- `bear/resource/attributes` for inspecting saved Resource method attributes and
  arguments without executing application PHP.
- `bear/resource/attributeIndex` for a deterministic, bounded inventory of Resource
  attribute facts across the workspace.
- `bear/contract/compare` for comparing exact request-name presence across a Resource
  method, request JSON Schema, and ALPS descriptor without claiming type or semantic
  equivalence.

### Changed

- Semantic API version 1 discovery and its contract snapshot now advertise nineteen
  read-only `bear/*` requests.
- Resource and Schema facts expose the additional static metadata needed for bounded
  contract-surface comparisons.
- Resource URI document links reuse one parsed syntax tree and one project lookup for
  all links in a document.

### Fixed

- Preserve numeric-only JSON Schema property names as strings throughout contract
  comparison results instead of raising a type error.
- Match incoming Link and Embed relations by their resolved Resource file so equivalent
  URI spellings and nested application contexts remain correct.
- Discover ImportApp declarations below hidden project ancestors, skip excluded or
  unreadable child directories safely, and refresh mappings after LSP file changes.
- Keep explicitly imported application namespaces out of the host application's `self`
  Resource inventory while retaining their configured import host.
- Read valid positional Link and Embed attribute arguments according to the current
  BEAR.Resource constructor signatures.
- Bound parsed Resource facts to a 128-entry least-recently-used cache.

## [0.1.5] - 2026-09-14

### Added

- Transport-independent semantic query services for Resource URIs, Routes, SQL IDs,
  Twig/Qiq templates, ALPS descriptors, and JSON Schemas.
- Sixteen read-only `bear/*` Language Server requests for identifier-based queries,
  project capabilities, Resource inventory and descriptions, incoming relations, and
  references without a document position.
- Semantic API version 1 discovery through `bear/project/info`, with a versioned
  contract snapshot for request signatures, response keys, envelopes, and statuses.
- Standard LSP Hover for Resource URIs, Routes, SQL IDs, templates, ALPS descriptors,
  and explicit JSON Schemas while preserving Phpactor's normal PHP Hover behavior.
- Standard LSP References for Routes, SQL IDs, explicit JSON Schemas, ALPS attribute
  usages, and static Twig/Qiq template references.
- A headless CLI client for sending custom requests to a real Phpactor stdio process.
- Real Phpactor stdio integration coverage from initialize through shutdown.

### Changed

- Existing LSP adapters delegate BEAR-specific resolution to reusable semantic query
  services instead of owning the framework rules themselves.
- Resource inventory and parsed Resource, ALPS, and Schema facts use bounded caches
  with content-based freshness checks and watched-file invalidation where supported.
- Semantic results report deterministic candidates, stable failure codes, and
  workspace-relative provenance with explicit freshness.

### Security

- Semantic queries enforce a canonical workspace boundary, reject symlink escapes and
  parent traversal, bound scanned input sizes and parser depth, and never fetch external
  ALPS or JSON Schema references.
- Invalid, missing, ambiguous, malformed, and outside-workspace inputs return structured
  failure results instead of executing application PHP or exposing exception traces.

[Unreleased]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.3.4...HEAD
[0.3.4]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.3.3...v0.3.4
[0.3.3]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.3.2...v0.3.3
[0.3.2]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.3.1...v0.3.2
[0.3.1]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.1.9...v0.2.0
[0.1.9]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.1.8...v0.1.9
[0.1.8]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.1.7...v0.1.8
[0.1.7]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.1.6...v0.1.7
[0.1.6]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.1.5...v0.1.6
[0.1.5]: https://github.com/suzumaze/bear-phpactor-extension/compare/v0.1.4...v0.1.5
