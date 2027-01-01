# Kiltau.SearchReplace

A backend module for Neos CMS, *Management → Search and replace*, that finds text across all pages and replaces it, with a preview. It writes only to your personal workspace: check and publish the replacements as usual.

![The preview of a replacement with the search form on the left, matches grouped by page, each showing the old and the new text, and one that is partly formatted and cannot be selected](Documentation/search-replace.png)

## How it works

1. Search. Matches are grouped by page and language, and can be limited to a language or site, match the case or whole words only.
2. Tick *Replace* and enter the replacement to preview each result. An empty replacement deletes the text.
3. Deselect what should stay and click *Replace selected*. A report lists what was replaced and skipped.
4. *Undo replacement* puts the previous values back in your workspace.

At most 500 matches are listed. Hidden content is included and marked; deleted content and whatever you may not read are left out. An outdated workspace without changes is updated first, one with changes is searched as it is, with a warning.

Only visible text is matched, never tags, attributes or link targets, and a replacement cannot add markup.

## What cannot be replaced

| Note in the preview | Reason |
|---|---|
| Partly formatted differently | The match crosses formatting |
| Too long | The result exceeds the maximum length of the field |
| May not edit | You have no permission to edit the element |
| Already the same | The replacement would not change anything |

A match that crosses formatting, such as a partly bold phrase, has to be changed by hand. A value changed after the search is skipped.

## Which properties are searched

String properties an editor writes inline or into a text field or text area. A property can decide for itself. The package excludes the URL path segment of documents this way, as changing it changes the address of the page:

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
- No regular expressions.
- Link targets, asset titles and references are not searched.

## Development

The module is built on `kiltau/module-ui`. The built files in `Resources/Public/` are committed: after changing a source, run `npm install && npm run build` in the package directory.

The tests in `Tests/Unit/` need nothing but PHPUnit. Those in `Tests/Functional/` run with Flow's functional test setup. They need MariaDB or MySQL, so set `driver: 'pdo_mysql'` and the database of your choice under `Neos.Flow.persistence.backendOptions` in `Configuration/Testing/Settings.yaml`. **Use a database of its own: it gets changed.** The tests bring their own content repository and node types.

```bash
FLOW_CONTEXT=Testing bin/phpunit -c Build/BuildEssentials/PhpUnit/FunctionalTests.xml <path to the package>/Tests/Functional
```

## License

[MIT](LICENSE)
