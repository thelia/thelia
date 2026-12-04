# Shop translations

A shop changes the wording of a Twig theme from the translations screen of the back
office, without touching the theme. Its changes are written to `local/I18n/symfony/`,
which no theme package and no `git pull` overwrites, and the framework translator reads
that directory after every catalogue. The next page shows the new wording; no cache
clear is needed.

In short, for an integrator:

1. Do not version `local/I18n/symfony/`, and keep it across deployments, as `local/I18n/`.
2. On several web servers, share that directory or copy it to each server.
3. Grant `admin.configuration.translations` with UPDATE to the profiles that translate.
4. To ship a wording with the project instead, edit it in debug: the screen then writes
   into the project's own theme, which you commit (see "Developer mode").

The rest of this page describes how the feature works, for developers who change it.
The test suites named at the end specify the behavior.

## Where the knowledge lives

| Piece | Repository | Entry point |
|---|---|---|
| Reading the shop's translations last | `thelia/thelia` | `Thelia\Core\Translation\Overlay\TranslationOverlayLoader`, `Thelia\Core\DependencyInjection\Compiler\RegisterTranslationOverlayPass` |
| Writing them | `thelia/thelia` | `Thelia\Core\Translation\Overlay\TranslationOverlayWriter` |
| Listing the messages of a theme, layer by layer | `thelia/thelia` | `Thelia\Core\Translation\Layer\TranslationLayerReader` |
| The screen | `thelia-templates/default-twig` | `TranslationsController`, `Service\Translation\SymfonyTranslation*`, `MessageFormatCheck`, the `bo-symfony-translations` Stimulus controller |

The core does not depend on the screen: a module can write translations with the
writer, and list them with the reader, without it.

## The overlay

One YAML file per domain and locale, `local/I18n/symfony/<domain>.<locale>.yaml`, not
versioned:

```yaml
# local/I18n/symfony/messages.fr_FR.yaml
Search: Trouver
Cart: Panier
```

`RegisterTranslationOverlayPass` adds the overlay after every other translation
resource (`TYPE_BEFORE_OPTIMIZATION`, priority -1000), so its keys win over the themes,
the bundles and the e-mail and PDF packages. It registers one resource per locale, which
loads every domain file of that locale, for each locale found when the container is
built:

- the locales the translator already has catalogues for;
- the enabled locales;
- the locales of the files already in the directory.

A file for any other locale is read once the container is rebuilt.

`TranslationOverlayWriter::write($domain, $locale, $messages)` changes the messages it
is given and keeps the others of the file. A null message removes the override, and the
file goes away with its last entry. It then deletes the compiled catalogues
(`var/cache/<env>/translations/catalogue.*`) of every locale, so the next request
rebuilds them. That rebuild takes about 0.06 s without debug; in debug, the first page
after a save can take several seconds, because every translation resource is checked
for freshness.

## Reading a theme layer by layer

A *layer* is one `translations/` directory: each theme of a chain has its own, and the
overlay is the last layer. A *surface* is what the screen edits for a picked theme: one
catalogue domain, the templates that use it, and its layers.

`TranslationLayerReader::read(TranslationSurface $surface, string $locale)` returns one
`TranslationEntry` per message, sorted by id. A `TranslationSurface` names:

- the catalogue domain (`messages` for Flexy, `backoffice`, `email`, `pdf`);
- the directories whose Twig templates are extracted;
- the catalogue layers (`CatalogueLayer`), the farthest parent theme first;
- the domains the templates translate into, when they differ from the catalogue domain.
  The back office templates translate without a domain (`messages`), which the
  back office reads from its `backoffice` catalogue on `/admin`.

An entry gives the reference wording (`en_US`), what each layer and the overlay say,
the wording shown (the last layer that defines it), whether a template uses it and
whether it is missing in the locale. Messages the templates use and no catalogue
defines are listed too.

Only Twig is extracted (`twig.translation.extractor`). PHP code mostly translates
through the Thelia translator, which does not read the Symfony catalogues: an override
of such a message would have no effect, so the reader does not offer it. A message that
PHP translates through the framework translator is still listed if a catalogue defines
it.

Reading Flexy takes about 0.9 s, the back office about 1.3 s (4,233 messages). Nothing
is cached: the screen reads again after each save.

## The translations screen

`/admin/configuration/translations` keeps its selectors. When the picked front office,
back office, e-mail or PDF theme, or one of its parents, ships a `translations/`
directory, the screen opens the framework editor instead of the Thelia one. The core,
the modules and the Smarty themes keep the Thelia editor, unchanged.

| Picked | Catalogue domain | Layers shown |
|---|---|---|
| Front office theme | `messages` | `translations/` of each theme of the chain, then the shop |
| Back office theme | `backoffice` | same |
| E-mail theme | `email` | same |
| PDF theme | `pdf` | same |

Each row shows the message, the wording of each theme, and a field with the shop's own
translation. A search box and a "missing only" filter work in the page, on every row.
The browser sends only the rows that changed, as JSON in one field: the back office
theme alone holds over 4,000 messages, which a form of one field per message could not
post under PHP's `max_input_vars`.

Before anything is written, `MessageFormatCheck` refuses a translation whose variables
(`%name%`, `%name`, `{name}`) differ from the reference, or that drops the plural forms
(`|`) of a plural reference. The same check runs in the page as the user types. If one
row is refused, nothing of the save is written. An empty field removes the shop's
translation, and the theme wording comes back.

Rights: reading needs `admin.configuration.translations` VIEW, saving needs UPDATE.
Without UPDATE, the fields are read-only and there is no save button. The Thelia
editor keeps its own rights (it saves under `admin.configuration.language`).

### Developer mode

Developer mode is on when the kernel runs in debug (`APP_DEBUG=1`, usually a
developer's machine). The screen then writes into the project's own theme, so the
change can be committed. The target is the picked theme itself: pick the project's
child theme, not the theme it extends. The screen writes `<domain>.<locale>.yaml` in
its `translations/` directory when both are true:

- the theme belongs to the project: Composer did not install it
  (`Composer\InstalledVersions`), since a package would lose the change at its next
  update;
- the translator reads YAML catalogues there: it is a front office or back office
  theme, and that directory has no `<domain>.*.php` catalogue. The translator loads
  only the `.php` catalogues of the e-mail and PDF themes.

In every other case, developer mode writes to the overlay, as a shop does. The screen
says which file it writes.

## Limits

- **Several web servers.** The overlay lives on the server that wrote it. A shop on
  several servers copies `local/I18n/symfony/` to each, or shares it. A server that
  does not share the cache keeps the old wording until its cache is cleared. The screen
  says so.
- **PHP messages** translated by the Thelia translator are not offered (see above).
- **Developer mode rewrites the theme file** with the YAML dumper: comments and key
  order of that file are lost on the first save.
- **A theme whose `template.xml` is invalid** (for example without `<languages>`) is
  left out of the selectors and gets neither editor.

## Checks in the theme repositories

The four themes shipped with Thelia (Flexy, default-twig, e-mail, PDF) run
`.github/scripts/check-translation-variables.php` in their CI: every translation keeps
the variables of its `en_US` reference. The e-mail and PDF themes also run
`check-translation-keys.php`: every key a template uses exists in the `en_US`
catalogue.

## Test suites

In the core:

- `tests/Unit/Core/Translation/Overlay/TranslationOverlayTest.php`
- `tests/Unit/Core/DependencyInjection/RegisterTranslationOverlayPassTest.php`
- `tests/Unit/Core/Translation/Layer/TranslationSurfaceTest.php`
- `tests/Unit/Core/Translation/Layer/TranslationLayerReaderTest.php`
- `tests/Integration/Core/Translation/TranslationOverlayTest.php` - a written override is
  rendered by the translator without a cache clear
- `tests/Integration/Core/Translation/TranslationLayerReaderTest.php`

In the default-twig theme:

- `tests/Unit/Translation/MessageFormatCheckTest.php`
- `tests/Unit/Translation/SymfonyTranslationSaverTest.php`
- `tests/Unit/Translation/SymfonyTranslationSurfaceResolverTest.php`
- `tests/Http/FrameworkTranslationsScreenTest.php` - the screen: listing, missing
  messages, saving, refusals, rights, token, themes the selector leaves out
