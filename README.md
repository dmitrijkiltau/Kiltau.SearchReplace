# Kiltau.SearchReplace

A backend module for Neos CMS, *Management → Search and replace*, that finds text across all pages and replaces it, with a preview, also [on the command line](#command-line). It writes only to a personal workspace: check and publish the replacements as usual.

![The preview of a replacement with a regular expression: on the left the search form with its options and filters, on the right the matches grouped by page, each showing the old and the new text, among them a link target and one that is partly formatted and cannot be selected](Documentation/search-replace.png)

## How it works

1. Search. Matches are grouped by page and language. The search can match the case or whole words only, take a [regular expression](#regular-expressions) or include [link targets](#link-targets), and can be limited to a language, a site, a page with its subpages or an element type. The page list shows the first 50 pages of the tree; any other page is found by its title. Element types are grouped into page and content types.
2. Tick *Replace* and enter the replacement to preview each result. An empty replacement deletes the text.
3. Deselect what should stay and click *Replace selected*. A report lists what was replaced and skipped.
4. *Undo replacement* puts the previous values back in your workspace.

The module lists at most 500 matches. Hidden content is included and marked; deleted content and whatever you may not read are left out. An outdated workspace without changes is updated first, one with changes is searched as it is, with a warning.

Only visible text is matched, never tags or attributes, and a replacement cannot add markup.

## Regular expressions

With *Regular expression*, the query is a [PCRE pattern](https://www.php.net/manual/en/reference.pcre.pattern.syntax.php) without delimiters, Unicode aware. It ignores case unless *Match case* is ticked.

- In the replacement, `$0` is the whole match, `$1` or `${1}` a group, `${name}` a named group and `$$` a dollar sign. A group keeps the exact bytes it had.
- `^` and `$` match at the ends of each line and block. No match spans two blocks.
- Matches without any text, such as those of `^` alone, are left out.
- An invalid expression, or one that takes too long on a text, is reported and nothing is listed.

## Link targets

With *Link targets*, the addresses of links are searched as well: the `href` of links in formatted text, and properties edited with the link editor (`Neos.Neos/Inspector/Editors/LinkEditor`), such as the target of a shortcut. Addresses are searched as they are stored, such as `node://…` for a link to a page. A replacement that would create a `javascript:`, `vbscript:` or `data:` link is refused.

## What cannot be replaced

| Note in the preview | Reason |
|---|---|
| Partly formatted differently | The match crosses formatting |
| Too long | The result exceeds the maximum length of the field |
| May not edit | You have no permission to edit the element |
| Would create a link that runs code | The new link target begins with `javascript:`, `vbscript:` or `data:` |
| Already the same | The replacement would not change anything |

A match that crosses formatting, such as a partly bold phrase, has to be changed by hand. A value changed after the search is skipped.

## Command line

```bash
./flow searchreplace:search --user jdoe --query 'Acme'
./flow searchreplace:search --user jdoe --query 'Acme' --replacement 'Ecma'
./flow searchreplace:replace --user jdoe --query 'http://acme\.example' --replacement 'https://acme.example' --regex --link-targets
```

Both commands work in the personal workspace of the user named, with what that user may see and edit. `search` changes nothing. `replace` replaces every match, without a limit on their number, and lists those it left alone. Check and publish in the workspace module, or discard there: the command has no undo. Since nobody is logged in, the history of the content repository records these changes as made by the system.

The options are `--match-case`, `--whole-words`, `--regex`, `--link-targets`, `--language de`, `--site <node name>`, `--page <node aggregate id>`, `--node-type <name>` and `--content-repository <id>`. See `./flow help searchreplace:replace`.

## Which properties are searched

String properties an editor writes inline or into a text field or text area, and with *Link targets* those of the link editor. A property can decide for itself. The package excludes the URL path segment of documents this way, as changing it changes the address of the page:

```yaml
'Neos.Neos:Document':
  properties:
    uriPathSegment:
      options:
        searchReplace:
          enabled: false
```

Exclude text fields that hold an address or another technical value the same way.

## Requirements

- Neos 9.2 or later (9.x)

## Installation

Run these in the root of your Neos installation:

```bash
composer require kiltau/search-replace
./flow flow:cache:flush
./flow resource:publish
```

There are no tables and nothing to set up.

## Access

All editors (`Neos.Neos:AbstractEditor`) can open the module. To limit it, change the permission for the privilege target `Kiltau.SearchReplace:Backend.Module.Management.SearchReplace`. Replacing needs the permission to edit that content.

## Limits

- Only the last replacement can be undone, once, until you log out or your session expires. A value changed since then is skipped. Undone elements still count as changes in your workspace. If you published the replacement, publish the undo as well.
- Asset titles and references are not searched.

## Development

The module is built on `kiltau/module-ui`. The built files in `Resources/Public/` are committed: after changing a source, run `npm install && npm run build` in the package directory.

The tests in `Tests/Unit/` need nothing but PHPUnit. Those in `Tests/Functional/` run with Flow's functional test setup. They need MariaDB or MySQL, so set `driver: 'pdo_mysql'` and the database of your choice under `Neos.Flow.persistence.backendOptions` in `Configuration/Testing/Settings.yaml`. **Use a database of its own: it gets changed.** The tests bring their own content repository and node types.

```bash
FLOW_CONTEXT=Testing bin/phpunit -c Build/BuildEssentials/PhpUnit/FunctionalTests.xml <path to the package>/Tests/Functional
```

## License

[MIT](LICENSE)
