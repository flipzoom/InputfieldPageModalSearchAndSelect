# InputfieldPageModalSearchAndSelect

An input for ProcessWire page reference fields. Selected pages form a sortable list, and a dialog with the page tree
and a search adds or removes them. Entries can be switched off without losing them.

![Dialog with page tree](docs/dialog.png)

![List of selected pages](docs/list.png)

## Features

- **Sortable list**: drag entries by the handle, or move them with the arrow keys. Works on touch screens.
- **Switch entries off**: they stay in the list, greyed out, but are not part of the field value. Your templates,
  selectors and API code only see active pages.
- **Page tree in a dialog**: starts at a page of your choice. Pages that cannot be selected, for example because of
  their template, are greyed out but can still be opened.
- **Search**: finds pages by words in any fields you choose, or by ID. You can select all results that are shown.
- **Large sites**: tree and results are loaded in steps.
- **Several pages or a single page**, whichever the field stores.
- **Native look**: uses the colors of the admin theme, including dark mode. Works on phones and with the keyboard.
- German translation included.

## Requirements

- ProcessWire 3.0.200 or newer. Tested with 3.0.279 and AdminThemeUikit.
- PHP 8.0 or newer. Tested with 8.3 and 8.5.

## Installation

1. Copy the files to `/site/modules/InputfieldPageModalSearchAndSelect/`.
2. In the admin, open *Modules > Refresh*, then install *Page Modal Search And Select*.
3. Edit a page reference field. On the *Input* tab, choose *Page Modal Search And Select* as input field type and save.

An existing field keeps its pages, because only the input changes.

For German texts, open *Setup > Languages*, edit the language and upload `languages/de.csv` as site translation file.

## Settings

The selectable pages are defined as usual on the *Input* tab of the field: parent, template and selector. The label is
defined there as well. These settings are specific to this input:

| Setting | Meaning | Default |
|---|---|---|
| Label of the button | Text of the button and title of the dialog, for example "Select categories". One text per language. | Select pages |
| Start of the page tree | First page of the tree. Does not change which pages can be selected. | Parent of the selectable pages, else the home page |
| Fields to search | Names of the fields, separated by spaces | `title name` |
| Search method | Parts of words, phrase, complete words, beginning, or exact text | Parts of words |
| Pages per step | How many pages are loaded at once | 50 |
| Highest number of pages | 0 for no limit | 0 |
| Entries can be switched off | Shows the switch for each entry | on |

## Entries that are switched off

They are stored in the [meta data](https://processwire.com/api/ref/page/meta/) of the edited page and not in the field.
Nothing has to change in your templates:

```php
foreach($page->related as $item) echo $item->title; // active pages only
```

To read them, use the module:

```php
$input = $modules->get('InputfieldPageModalSearchAndSelect');
$pages = $input->getDisabledPages($page, 'related');
```

More about the API, hooks and the use in your own forms: [API.md](API.md)

## Good to know

- Fields for a single page have no switch.
- A page that has not been saved yet has no place to store switched off entries, so the switch appears after the first
  save.
- Copies of a page also copy the entries that are switched off. Versions and drafts of a page share them with the page.
- Selectable pages from custom PHP code or from hooks to `InputfieldPage::getSelectablePages` are not used by the
  dialog. Use a selector or the hook in [API.md](API.md).
- When the module is uninstalled, its fields switch to an input of ProcessWire. The active pages stay, the entries that
  were switched off are deleted.

## Tests

The tests create their own field, templates and pages, and delete them at the end. Use a development site on which the
module is installed.

```
php tests/run.php /path/to/processwire
```

## Credits

Inspired by [InputfieldPageModalSelect](https://github.com/jlahijani/InputfieldPageModalSelect) by Jonathan Lahijani.
This module is a separate implementation.

## License

[MIT](LICENSE)
