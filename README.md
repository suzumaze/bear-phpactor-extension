# suzumaze/bear-phpactor-extension

English | [日本語](README.ja.md)

Adds [BEAR.Sunday](https://bearsunday.github.io/manuals/1.0/en/) semantics to [Phpactor](https://phpactor.readthedocs.io/), so standard [LSP](https://microsoft.github.io/language-server-protocol/) operations understand Resource URIs, SQL, JSON Schema, ALPS, Router, Twig, and Qiq conventions.

```text
BEAR.Sunday semantics
        ↓
bear-phpactor-extension
        ↓
Phpactor / LSP
        ↓
VS Code / Neovim / Emacs / other LSP clients
```

This package registers Phpactor locators, providers, and completors. It does not implement editor-specific APIs, render templates, execute application PHP, or provide MCP tools.

## Requirements

- [PHP](https://www.php.net/) 8.2 or later
- [Composer](https://getcomposer.org/)
- Phpactor compatible with the versions in [`composer.json`](composer.json)
- A BEAR.Sunday project with `autoload.psr-4` configured

## Features

| BEAR.Sunday semantic | LSP operation and result |
|---|---|
| [Resource URI](https://bearsunday.github.io/manuals/1.0/en/resource.html) | Definition, References, Hover, URI Completion, and Document Link for `app://self/user` |
| [SQL](https://bearsunday.github.io/manuals/1.0/en/database.html) | Definition, References, and Hover for `#[DbQuery('point_distance')]` and `@Query("point_distance")` |
| [JSON Schema](https://bearsunday.github.io/manuals/1.0/en/validation.html) | Definition, Type Definition, References, Hover, and body-property Completion |
| [ALPS](https://bearsunday.github.io/manuals/1.0/en/apidoc.html) | Definition, References, and Hover for descriptors selected through `apidoc.xml` |
| [Twig and Qiq](https://bearsunday.github.io/manuals/1.0/en/html.html) | Definition, References, Hover, and Document Link for static template references; Definition from `#[Embed]` relations |
| [Aura Router](https://bearsunday.github.io/manuals/1.0/en/router.html) | Definition, References, and Hover from a route name to its Page Resource |
| Static inconsistencies | Standard LSP diagnostics for broken explicit BEAR references in the current editor buffer |

Project roots and namespace prefixes come from the project's `composer.json`. Normal PHP definitions remain handled by Phpactor.

## Editor diagnostics

Phpactor publishes warning diagnostics with source `bear` for direct static Resource calls,
Route, SQL, JSON Schema, ALPS, Twig, and Qiq references that are statically missing,
ambiguous, invalid, or malformed. The provider analyzes only the current editor buffer
and resolves its targets from saved workspace files; it does not rescan the project on
each edit. Files that have not yet been saved once are not analyzed.

The full saved-project query `bear/project/diagnostics` additionally checks Resource
parse failures, Link/Embed target methods, full body assignments that drop `#[Embed]` keys,
and contract-name differences. The editor
provider intentionally omits those project-wide checks. It is named `bear` and follows
Phpactor's standard `language_server.diagnostics_*` settings; include or exclude it
through `language_server.diagnostic_providers` when selecting providers explicitly.

## Headless semantic queries

Standard position-based LSP methods remain the primary interface. For clients that
already have a BEAR identifier but no open document position, the Language Server also
provides read-only `bear/*` requests for project, Resource, Route, SQL, Template,
ALPS, Schema, DI, and AOP facts. Resource attribute facts and their workspace inventory are
available without executing application PHP. `bear/project/diagnostics` aggregates
evidence-backed problems in explicit saved-source references while keeping per-item
failures out of the outer query status. `bear/project/contractCoverage` reports where
request/response JSON Schema and ALPS contract surfaces are available, absent, dynamic,
or unresolved without treating optional adoption gaps as project errors.
Its `scheme` selector and whole-project `summary.schemes` split `app` and `page`
URIs without claiming either scheme proves public exposure or JSON rendering.
`bear/project/info` reports the stable `bear-semantic` protocol name, its
available requests, and its capabilities. The additive contract is documented in
[`docs/lsp-semantic-requests.md`](docs/lsp-semantic-requests.md).

`bear/resource/describe` keeps declarative `#[Link]`/`#[Embed]` relations in
`relationsOut` and reports direct static `$resource`/`$this->resource` calls separately
as `referencesOut`; coverage fields make both boundaries explicit.

`bear/di/bindings` inventories static `to`, `toProvider`, `toInstance`,
`toConstructor`, `toNull`, and untargeted declarations, including qualifiers and scope,
and `bear/aop/pointcuts` inventories static `bindInterceptor` declarations and their
matcher syntax trees. Pass an optional literal `applicationContext` such as
`dev-html-app` to restrict either inventory to workspace modules reached by the saved
context convention, inheritance, and static module-install edges. This remains a
saved-source projection, not a claim about the winning DI binding, evaluated pointcut,
or woven runtime behavior. Dynamic or unsupported forms remain visible as reasoned
`unresolved` items.
`bear/di/moduleGraph` exposes a bounded workspace Module source map when no context is given,
including direct declaration counts and source locations. With a context it keeps the context
segments and workspace inheritance/`install()`/`override()` edges. External and dynamic edges
remain explicit; vendor expansion, control-flow evaluation, precedence, and container
construction stay outside the claim. A node's exact class name links to
`bear/di/moduleDeclarations` for declaration details.
`bear/di/bindings` reads saved source without executing Modules, providers, or constructors.

Use `bear/app/contexts` to discover declared entry-point contexts without selecting a default.
Use `bear/di/bindingLookup` with an explicit context to inspect binding selections, declaration
locations and discarded alternatives; filter conflicts or Resource bindings before pagination.
Unknown composition conditions make every selection provisional. A binding whose target is chosen by a
ternary with an unknown condition is `branch_dependent` and lists both targets. See [DI inspection](docs/di-inspection.md).

For a source-first DI investigation, start with `bear/di/moduleGraph` without a context, then
open a relevant Module with `bear/di/moduleDeclarations`. Each direct binding and pointcut has
its own source path and line for editor navigation. If the question depends on a context,
choose an entry-point candidate explicitly and pass it to the graph and declaration request:
the returned route shows how that Module was reached in saved workspace source. Ask
`bear/di/bindingLookup` for a particular type when its composition history matters. These
queries answer a question without requiring a whole-module diagram or runtime container.

`bear/di/container` goes further for one context: it interprets application and installed
vendor modules as data, applies Ray.Di's composition rules, and returns the resulting
bindings with their owning modules. Runtime-only values and the branches that depend on them
are listed as unknowns rather than guessed. An optional explicit `environment` profile decides
known environment branches; environment files are never read. Whole object graph generation
is archived separately and is not part of this inspection API.

An IDE is not required. The included client starts a real Phpactor stdio process:

```bash
php tools/semantic-lsp-query.php /path/to/bear-project \
  bear/resource/describe \
  '{"uri":"app://self/user","contextPath":"src/Resource/App/User.php"}'
```

For an AI client auditing cache and Resource metadata across a workspace:

```bash
php tools/semantic-lsp-query.php /path/to/bear-project \
  bear/resource/attributeIndex \
  '{"scheme":"app","limit":50,"offset":0}'
```

To compare exact request-name presence across a Resource method, JSON Schema,
and ALPS descriptor without claiming type or semantic equivalence:

```bash
php tools/semantic-lsp-query.php /path/to/bear-project \
  bear/contract/compare \
  '{"uri":"app://self/user","method":"onPost","schemaKind":"request"}'
```

Response comparison can also include statically proven `$this->body` keys. It
accepts only straight-line literal-key array assignments; dynamic or conditional
body construction remains explicitly `unsupported` instead of being guessed.

To inspect bounded project-wide diagnostics without booting the application:

```bash
php tools/semantic-lsp-query.php /path/to/bear-project \
  bear/project/diagnostics \
  '{"limit":100,"offset":0}'
```

To find Resource methods that can benefit from JSON Schema or ALPS adoption:

```bash
php tools/semantic-lsp-query.php /path/to/bear-project \
  bear/project/contractCoverage \
  '{"limit":100,"offset":0,"gapsOnly":true,"scheme":"page"}'
```

To inspect statically declared DI bindings without creating a container:

```bash
php tools/semantic-lsp-query.php /path/to/bear-project \
  bear/di/bindings \
  '{"limit":50,"offset":0}'
```

Both project-wide reports use stable offset pagination and an approximate serialized-byte
budget; a page can be shorter than the requested `limit`. Advance `offset` by the actual
number of returned items while `truncated` is true. Diagnostics accepts its published
1–200 limit range (default 100); contract coverage accepts 1–100 (default 100).
The budget is not a strict wire-size guarantee for an unusually large single item.

These requests inspect saved workspace files only. They do not execute the BEAR
application, modify files, access the network, or provide an MCP server.

## Twig and Qiq

Template navigation implements only confirmed BEAR.Sunday relationships from the standard [Qiq](https://bearsunday.github.io/manuals/1.0/en/html-qiq.html) and [Twig](https://bearsunday.github.io/manuals/1.0/en/html-twig-v2.html) layouts.

| Reference | Supported cursor position | Target |
|---|---|---|
| Twig path | Static string in the first argument of `extends`, `include`, or `include()`, or the second argument of `block()` | Existing template under `src/Resource`, then `var/templates` |
| Qiq path | Static string in `setLayout()`, `render()`, or `extends()`, in Qiq helper syntax or native PHP | Existing `.php` template under `var/qiq/template`; `./` and `../` are relative to the current template |
| Twig Embed relation | Leading variable in `{{ rel }}` or `{{ rel|raw }}` under `var/templates/{App,Page}/.../*.html.twig` | Twig template for the Resource declared by the parent Resource's `#[Embed]` |
| Qiq Embed relation | `$rel` in `{{= $rel }}` or `{{h $rel }}` under `var/qiq/template/{App,Page}/.../*.php`; legacy `$this->rel` is also accepted | Qiq template for the Resource declared by the parent Resource's `#[Embed]` |

Embed navigation reads only named static string arguments `rel:` and `src:`. Absolute `app://self/...` and `page://self/...` URIs are supported. A relative `/...` source inherits the parent Resource scheme and resolves against `self`.

Dynamic expressions, Twig imports and property expressions, unknown Qiq/PHP calls, imported-app Resources, custom template roots, and ambiguous conventions are not resolved.

## Installation

Phpactor and this package must share one Composer autoloader.

Commands in this section run in a terminal, not in an editor command palette.

### VS Code

Use [Phpactor Setup for BEAR.Sunday](https://github.com/suzumaze/phpactor-setup-for-bear-sunday). It installs a tested Phpactor/core combination outside the project, configures the official VS Code client, and provides commands to inspect or update this core package.

### Manual global installation

[Phpactor recommends](https://github.com/phpactor/phpactor#installation) installing the language server outside project dependencies. The following creates a dedicated installation:

```bash
mkdir -p ~/.local/share/phpactor-bear
cd ~/.local/share/phpactor-bear
composer init --no-interaction --name=local/phpactor-bear
composer config minimum-stability dev
composer config prefer-stable true
composer require \
  phpactor/phpactor:2026.07.22.0 \
  phpactor/language-server-protocol:3.17.4 \
  suzumaze/bear-phpactor-extension
```

Generate Phpactor's global extension list while preserving other keys in an existing valid config:

```bash
mkdir -p "${XDG_CONFIG_HOME:-$HOME/.config}/phpactor"
cd "${XDG_CONFIG_HOME:-$HOME/.config}/phpactor"
PHPACTOR_BIN="$HOME/.local/share/phpactor-bear/vendor/bin/phpactor" \
  "$HOME/.local/share/phpactor-bear/vendor/bin/bear-phpactor-init"
```

Point the editor's Phpactor path to:

```text
~/.local/share/phpactor-bear/vendor/bin/phpactor
```

To update only this package within the compatible range:

```bash
cd ~/.local/share/phpactor-bear
composer update suzumaze/bear-phpactor-extension --with-dependencies
cd "${XDG_CONFIG_HOME:-$HOME/.config}/phpactor"
PHPACTOR_BIN="$HOME/.local/share/phpactor-bear/vendor/bin/phpactor" \
  "$HOME/.local/share/phpactor-bear/vendor/bin/bear-phpactor-init"
```

### Project-local installation

If Phpactor is already managed by the project, install the packages together and run the initializer from the project root:

```bash
composer require --dev \
  phpactor/phpactor:2026.07.22.0 \
  phpactor/language-server-protocol:3.17.4 \
  suzumaze/bear-phpactor-extension
vendor/bin/bear-phpactor-init
vendor/bin/phpactor config:trust --trust
```

Set the LSP client to the same installation's `vendor/bin/phpactor`. Re-run `bear-phpactor-init` after changing Phpactor versions because `container.extension_classes` replaces, rather than extends, Phpactor's built-in list.

## Editor requirements

An LSP client must start this Phpactor binary with `language-server` and send the relevant document to it.

Qiq templates use `.php` and normally reach Phpactor. The official [Phpactor VS Code client](https://github.com/phpactor/vscode-phpactor) does not select Twig documents by default. For the BEAR standard `.html.twig` layout, VS Code users can apply this workspace-local workaround:

```json
{
    "files.associations": {
        "*.html.twig": "php"
    }
}
```

This sends Twig as PHP and can affect highlighting, diagnostics, formatting, and other Twig extensions. Clients with configurable document selectors should attach Phpactor directly to Twig instead.

## Resolution rules

- Definitions are returned only when the cursor is on a supported reference and the target exists.
- Targets must remain inside the workspace; traversal and arbitrary external paths are rejected.
  Editor navigation may additionally follow an ImportApp package root recorded by Composer in
  `vendor/composer/installed.json`, including a path-repository symlink. Read-only `bear/*`
  requests keep the stricter workspace-only boundary.
- Invalid syntax, missing files, and unsupported expressions return no result instead of throwing.
- Static analysis only is used. Templates are not rendered and application PHP is not executed.
- Multiple Resource candidates are sorted and presented by fully qualified name for definitions. Ambiguous reference-search sites are treated as unresolved.
- Repeated Embed relations resolve only when every occurrence points to the same normalized Resource URI.

## Definition behavior

- Resource URI, SQL, attribute-based JSON Schema, ALPS, Router, and template relationships use **Go to Definition**.
- A Resource class declaration uses **Go to Type Definition** for its convention-based JSON Schema. Normal **Go to Definition** remains owned by Phpactor.
- Router navigation uses the first argument as the route name. The second argument is an HTTP path and is intentionally not a jump site; `$map->attach()` is also excluded.

## Known limitations

- Template paths follow only the default BEAR Twig and Qiq loader layouts.
- The official VS Code client needs the Twig workaround described above.
- SQL definitions land at the beginning of the `.sql` file.
- Reference search reads saved files only and scans only `autoload` / `autoload-dev` PSR-4 roots.
- Resource completion uses a text scan for `extends ... ResourceObject`, which can produce extra candidates.
- Windows drive-letter paths are guarded for template resolution but remain incomplete in PSR-4 directory resolution.

## Related projects

- [Phpactor Setup for BEAR.Sunday](https://github.com/suzumaze/phpactor-setup-for-bear-sunday): VS Code installation and update wrapper for this package
- [BEAR.Sunday Extension Pack](https://marketplace.visualstudio.com/items?itemName=YukiAdachi.vscode-bear-sunday-extension-pack): earlier VS Code-specific implementation
- [idea-php-bearsunday-plugin](https://github.com/bearsunday/idea-php-bearsunday-plugin): PhpStorm plugin with JetBrains-specific features

These projects use different architectures and do not replace one another.

## Development

```bash
composer check
```

The suite includes unit tests and real Phpactor stdio sessions from initialize through shutdown.
The repository also ships standalone project-level verification tools:

- `tools/coverage.php`: compare definition targets with independently computed conventions.
  `--assert-clean --expect-sites=N` turns the report into a reproducible CI gate.
- `tools/misfire.php`: probe positions where the extension must remain silent.
  `--assert-clean --expect-sites=N --expect-probes=N` fails on false positives,
  ambiguous pickers, missing responses, or a changed fixed corpus.

The scheduled regression job reads a pinned BEAR.Kata source snapshot without installing
its dependencies or running the application. These measurements are regression oracles for
the human-readable conventions documented here, not a replacement for those conventions.
- `tools/references.php`: compare Resource references and verify definition round trips.
- `tools/latency.php`: measure cold and warm definition latency.
- `tools/verify-invariants.php`: check end-to-end LSP invariants mechanically.
- `tools/verify-kata-conventions.php`: measure convention-based Schema reach in BEAR.Kata.
- `tools/qr-graph-parity.php`: compare the extension's output with `qr-graph dump` (see below).

These tools require an explicit target application and are not run by the normal unit-test suite.

### Checking the extension against `qr-graph`

[`qr-graph`](https://github.com/bearsunday/BEAR.QueryRepositoryGraph) reads the same source declarations as
this extension (`#[Cacheable]`, `#[Embed]`, `#[Refresh]`, `#[Purge]`, ...) and prints them as a cache graph.
Where both report the same fact they must agree, so a disagreement means one of them misreads the code.

```bash
cd /path/to/bear-app && vendor/bin/qr-graph dump > dump.jsonl       # meta.version 7
php tools/qr-graph-parity.php /path/to/bear-app /path/to/dump.jsonl
```

One JSON line per finding (`axis`, `uri`, `side` = `dump_only` / `extension_only` / `differs`, `dump`,
`extension`, `source`), then a `summary` line. Exit code 0 means no finding, 1 findings, 2 a dump that cannot be
used (any `meta.version` but 7). The check does not depend on `qr-graph`; its unit tests use a hand-written dump.
It has been verified on a public application and on a private application.

What each count in the summary is a count of is in its `axisNotes`; the ones that are easy to misread:

- `node` joins the two sides on the class `bear/resource/resolve` gives a URI, not on its spelling (qr-graph
  writes `blog-posting` where the extension lists `blogPosting`); the pairs that differ are printed. `nodeRoundTrip`
  checks that every URI the extension lists resolves back to the class it was listed for.
- `cacheable` is the presence of `#[Cacheable]` on both sides. `cacheableArguments` compares the arguments written
  by name against the dump field of the same name; an argument that cannot be compared (positional, not a
  literal, no dump field) is counted and listed under `cacheableArguments.notCompared`, and is never an
  agreement.
- `refresh`, `purge` and `dependsOn` are compared on the written `uri` argument (by name, a full URI): the
  extension does not resolve them. `embed` and `collection` compare the target the extension resolved. A
  constant expression (`self::BASE . '/item{?id}'`, `Routes::STOCK`) counts as written by the string the
  extension evaluated it to. A positional, unevaluated or path-only argument is not comparable and is counted in
  `writtenArgumentsNotComparable`; the check holds no constructor positions and no rule for qualifying a path.
- `methods` lists only what qr-graph would list: a method that declares something it reads there (`#[Refresh]`
  and `#[Purge]` on a write method only, `#[DependsOn]` on `onGet` only), and every write method of a class that
  has an `onGet`. Any other method of the extension is `unobservable`, not a disagreement. The extension reads
  inherited methods as PHP does (the nearest parent's, unless the class redeclares it), and `#[DependsOn]` on
  every `onGet()` up the chain, as qr-graph does.
- `layout` compares, per resource, the layout class, its name and the rel and target of each part in order. The
  parts are not under `embed`, in the dump or in the extension. qr-graph lists a layout only on a resource that
  has an `onGet()` and that BEAR.Resource accepts, so an extension layout without one is `unobservable`, and one
  with a problem (`multiple_layouts`, `no_own_embed`, `rel_in_layout_and_method`) is a difference.
- `notExercised` lists the axes neither side has a single declaration of, and `notCompared` what only one side
  reports: the dump fields the extension does not report (none at present) and `purgeAll`, the number of
  `#[PurgeAll]` the extension found, which qr-graph's dump has no field for.

Where the extension reads less than PHP does, it says so, and the check never counts that as agreement. These are
the differences from qr-graph, which reflects the loaded classes:

- Constants are evaluated from source: strings, integers, `.`, array `+`, array literals and `self::` / `parent::`
  / `Fqcn::X` constants of readable classes. Enum cases, global constants, floats, booleans, `null`, `::class`,
  `static::`, calls, interpolated or escaped strings, constants of traits or interfaces and constants in classes
  that cannot be read are refused: the relation stays unresolved with a `detail` (`constant_not_read: X::Y`). An
  `#[Embed]` left unresolved is a finding (`differs`, showing the reason); the `uri` of a `#[Refresh]`, `#[Purge]`
  or `#[DependsOn]` and the `href` of a collection `#[Link]` that cannot be read are counted in
  `writtenArgumentsNotComparable` and each hides one dump entry (`skipped`), which is not matched.
- Classes come from the project's PSR-4 map and, for `vendor/`, from the maps Composer generated, read as text.
  Without an installed `vendor/`, a parent or a constant of a package is not read. `methodsIncomplete`
  (`parent_not_read`, `trait_not_read`, `trait_declares_resource_method`, `trait_adaptation`) says that the method list may be
  missing methods.
- A class attribute is a layout only if its class extends `AbstractResourceLayout`, which needs that class read:
  `classAttributesNotRead` lists the attributes whose class (or a parent of it) was not, and each one masks one
  dump layout instead of being taken for "no layout". `appliesToOnGet: "unknown"` is a layout on a class whose
  chain could not be read, where no `onGet()` was found.
- qr-graph lists any public method whose name starts with `on`; the extension lists the `on` + capital letter ones
  BEAR.Resource calls.

The extension side is read through the requests an MCP client calls: `bear/resource/list` and
`bear/resource/attributes`. The method list and the Link/Embed relations the extension resolved are not in the
attributes response; they come from the facts query the handler is built on (one parse, shared). Only
`bear/resource/describe` serialises them, and it also composes the application's DI contexts on every call
(about a second per resource on a small application, over ten on a large one).
