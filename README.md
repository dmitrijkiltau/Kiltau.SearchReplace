# Kiltau.SearchReplace

A backend module for Neos CMS that finds text across all pages and replaces it, with a preview.

It adds *Management → Search and replace* to the backend. The module reads and writes only your personal workspace, never the live site: replacements are ordinary unpublished changes, which you check and publish as usual.

![The preview of a replacement with the search form on the left, matches grouped by page, each showing the old and the new text, and one that is partly formatted and cannot be selected](Documentation/search-replace.png)

## How it works

1. Enter the text to search for in the sidebar. Every match is shown in its context, highlighted and grouped by page and language.
2. To replace, tick *Replace* and enter the replacement. The list then shows the result of each replacement, and every match has a check box. An empty replacement deletes the text, and the button reads *Delete selected*.
3. *Replace selected* writes the chosen matches into your workspace.
4. The report lists what was replaced and what was skipped, and links to the changes in the workspace module.

The search can be limited to a language or a site, match the case, or match whole words only. It lists at most 500 matches. Hidden content is included and marked, deleted content is left out, as is everything you may not read. An outdated workspace without changes is updated first. One with changes is searched as it is, with a warning.

## Formatted text

Text written inline is HTML, text fields hold plain text.

- Only the visible text is matched, never tags or attributes. Link targets stay as they are.
- Character references count as the character they stand for, and a non-breaking space matches a space.
- The replacement is escaped, so it cannot add markup.
- Everything outside a replaced match keeps its exact bytes.
- A match that crosses formatting, such as a partly bold phrase, is shown but cannot be selected. Change it by hand.

## What cannot be replaced

| Note in the preview | Reason |
|---|---|
| Partly formatted differently | The match crosses formatting |
| Too long | The result exceeds the maximum length of the field |
| May not edit | You have no permission to edit the element |
| Already the same | The replacement would not change anything |

A value that was changed after the search is skipped when replacing. Each element is saved on its own, so one that fails does not stop the others.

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

- There is no undo. Discarding in the workspace module also discards your other changes to the same content.
- No regular expressions.
- Link targets, asset titles and references are not searched.
- The module uses Fusion components that `neos/workspace-ui` marks as internal, so check it after Neos updates.

## Development

Fusion is in `NodeTypes/`: one prototype per file in `Component/<Name>/`, controller views in `Actions/`.

The sources of the styles and scripts are in `Resources/Private/`. The built files in `Resources/Public/` are committed, so that installations need no asset build. After changing a source, run in the package directory and commit the result:

```bash
npm install
npm run build
```

## License

[MIT](LICENSE)
