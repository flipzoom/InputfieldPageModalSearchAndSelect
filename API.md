# InputfieldPageModalSearchAndSelect API

## Set up a field with the API

```php
$field = $fields->get('related');
$field->setArray([
	'inputfield' => 'InputfieldPageModalSearchAndSelect',
	'template_id' => $templates->get('product')->id,
	'labelFieldName' => 'title',
	'selectLabel' => 'Select products',
	'treeRootId' => $pages->get('/products/')->id,
	'modalSearchFields' => 'title name body',
]);
$field->save();
```

| Property | Type | Meaning |
|---|---|---|
| `parent_id` | int | Only pages below this page, at any level, can be selected |
| `template_id`, `template_ids` | int, array | Templates that can be selected |
| `findPagesSelector` | string | Selector for the pages that can be selected. `limit` and `start` are ignored |
| `labelFieldName` | string | Field for the label, or a format like `{parent.title}: {title}` |
| `allowUnpub` | bool | Unpublished pages can be selected |
| `maxSelectedItems` | int | Highest number of pages. 0 for no limit, 1 for a single page |
| `selectLabel` | string | Label of the button and title of the dialog. For other languages add the language ID to the name, like `selectLabel1234` |
| `treeRootId` | int | First page of the tree |
| `modalSearchFields` | string | Fields to search, separated by spaces |
| `modalSearchOperator` | string | `%=`, `*=`, `~=`, `^=` or `=` |
| `modalPageSize` | int | Pages per step, 5 to 500 |
| `allowDisable` | bool | Entries can be switched off |
| `disabledValue` | array or null | Switched off entries as page ID => position. Only for forms without a page field |

Parent, templates and selector are combined, so a page has to match all of them. Without any of them, all pages except
those of the admin can be selected.

## Entries that are switched off

All methods accept the field as object, name or ID.

```php
$input = $modules->get('InputfieldPageModalSearchAndSelect');

// PageArray with the pages that are switched off
$input->getDisabledPages($page, 'related');

// Page ID => position in the complete list
$input->getDisabled($page, 'related');

// Replaces the switched off entries. An empty array removes them.
$input->setDisabled($page, 'related', [1234 => 0]);
```

`setDisabled()` does not change the value of the field. To switch an entry off with the API, remove the page from the
field value as well. If a page is in both, it counts as active.

## Use in your own forms

The input also works without a page reference field. The value is always a list of page IDs. It accepts a `Page`, a
`PageArray`, an array of IDs or a string with IDs.

```php
$input = $modules->get('InputfieldPageModalSearchAndSelect');
$input->attr('name', 'categories');
$input->label = 'Categories';
$input->template_id = $templates->get('category')->id;
$input->attr('value', [1012, 1013]);
$form->add($input);

if($form->isSubmitted() && $form->process()) {
	$ids = $form->getValueByName('categories'); // [1013, 1012]
}
```

The dialog needs an admin page. It does not work in forms on the front end.

To let users switch entries off in such a form, set `disabledValue` to an array, and store it yourself afterwards:

```php
$input->disabledValue = $storedDisabled ?: [];
// after processing the form
$storedDisabled = $input->disabledValue;
```

## Hooks

`selectableSelector` changes which pages can be selected. It applies to the tree, the search and the check when saving.

```php
$wire->addHookAfter('InputfieldPageModalSearchAndSelect::selectableSelector', function(HookEvent $event) {
	$page = $event->arguments(1);  // page that is edited, or a NullPage
	$field = $event->arguments(2); // field, or null in your own forms
	if($field && $field->name === 'related') $event->return .= ", category=$page->category";
});
```

`pageLabel` changes the label of a page. Return plain text, it is encoded for you.

```php
$wire->addHookAfter('InputfieldPageModalSearchAndSelect::pageLabel', function(HookEvent $event) {
	$page = $event->arguments(0);
	if($page->template->name === 'product') $event->return .= " ($page->sku)";
});
```

Add the hooks in `/site/ready.php`, so that they also apply to the requests of the dialog.

## Security

- The dialog only gets answers on an admin page that the user may open.
- The rules for the selection are signed with a key of the installation and are bound to the user. Changed rules are
  rejected.
- New pages are checked again when the form is saved. Pages that were already selected may stay, even if the rules
  became stricter.
- Pages that cannot be selected are only part of the tree if the user may see them in the page tree of the admin.
- As with the other inputs for page references, all pages that match the rules of the field are offered, even if the
  user has no access to them. Add `check_access=1` to the selector to change this.
