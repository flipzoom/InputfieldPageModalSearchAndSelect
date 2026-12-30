<?php namespace ProcessWire;

/**
 * Tests of the module InputfieldPageModalSearchAndSelect
 *
 * Usage: php tests/run.php /path/to/processwire
 *
 * The module has to be installed there. The tests create their own field, template and pages and delete them at the
 * end. Please use a development site.
 */

if(PHP_SAPI !== 'cli') exit;
$path = rtrim($argv[1] ?? '', '/\\');
if(!is_file("$path/index.php")) exit("Usage: php tests/run.php /path/to/processwire\n");
chdir($path);
require "$path/index.php";

$wire = wire();
$modules = $wire->modules;
$pages = $wire->pages;
$fields = $wire->fields;
$templates = $wire->templates;
const MODULE = 'InputfieldPageModalSearchAndSelect';
if(!$modules->isInstalled(MODULE)) exit("Please install the module first.\n");
$wire->users->setCurrentUser($wire->users->get('template=user, roles=superuser, sort=id'));

$passed = $failed = 0;
$check = function(string $label, $expected, $actual) use(&$passed, &$failed) {
	if($expected === $actual) {
		$passed++;
		return;
	}
	$failed++;
	echo "FAILED: $label\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n";
};

/** Remove everything that the tests created, also after an earlier run that was interrupted */
$cleanUp = function() use($pages, $fields, $templates) {
	foreach($pages->find('parent=1, name^=pmss-test-, include=all') as $page) $pages->delete($page, true);
	foreach(['pmss_test_page', 'pmss_test_item', 'pmss_test_folder'] as $name) {
		$template = $templates->get($name);
		if(!$template) continue;
		$fieldgroup = $template->fieldgroup;
		$templates->delete($template);
		wire('fieldgroups')->delete($fieldgroup);
	}
	if($fields->get('pmss_test_reference')) $fields->delete($fields->get('pmss_test_reference'));
};
$cleanUp();

try {
	// A tree with a folder, items on two levels, an unpublished and a hidden item, and a page outside of the folder.
	$createTemplate = function(string $name, array $names) use($fields) {
		$fieldgroup = new Fieldgroup();
		$fieldgroup->name = $name;
		foreach($names as $fieldName) $fieldgroup->add($fields->get($fieldName));
		$fieldgroup->save();
		$template = new Template();
		$template->name = $name;
		$template->fieldgroup = $fieldgroup;
		$template->save();
		return $template;
	};
	$folderTemplate = $createTemplate('pmss_test_folder', ['title']);
	$itemTemplate = $createTemplate('pmss_test_item', ['title']);
	$createPage = function(string $template, $parent, string $title, array $status = []) use($pages) {
		$page = $pages->newPage(['template' => $template, 'parent' => $parent]);
		$page->title = $title;
		$page->name = 'pmss-test-' . wire('sanitizer')->pageName($title, true);
		foreach($status as $name) $page->addStatus($name);
		$page->save();
		return $page;
	};
	$folder = $createPage('pmss_test_folder', $pages->get(1), 'Folder');
	$alpha = $createPage('pmss_test_item', $folder, 'Alpha red bicycle');
	$beta = $createPage('pmss_test_item', $folder, 'Beta <b>blue</b> bicycle');
	$subfolder = $createPage('pmss_test_folder', $folder, 'Subfolder');
	$gamma = $createPage('pmss_test_item', $subfolder, 'Gamma green car');
	$draft = $createPage('pmss_test_item', $folder, 'Draft', [Page::statusUnpublished]);
	$hidden = $createPage('pmss_test_item', $folder, 'Hidden item', [Page::statusHidden]);
	$outside = $createPage('pmss_test_item', $pages->get(1), 'Outside bicycle');

	$field = new Field();
	$field->type = $modules->get('FieldtypePage');
	$field->name = 'pmss_test_reference';
	$field->label = 'References';
	$field->setArray(['derefAsPage' => 0, 'inputfield' => MODULE, 'parent_id' => $folder->id, 'template_id' => $itemTemplate->id, 'labelFieldName' => 'title']);
	$field->save();
	$editedTemplate = $createTemplate('pmss_test_page', ['title', 'pmss_test_reference']);
	$edited = $createPage('pmss_test_page', $pages->get(1), 'Edited page');

	/** Values of a form, as ProcessWire passes them to the inputs */
	$request = function(array $values) { return (new WireInputData($values)); };
	/** Get the input exactly as the page editor does it */
	$getInput = function(?Page $page = null) use(&$edited) {
		$page = $page ?: $edited;
		$wrapper = $page->getInputfield('pmss_test_reference');
		return [$wrapper, $wrapper->getInputfield()];
	};
	/** Send the form of the page editor and save the page */
	$submit = function(string $value, string $disabled = '') use($getInput, &$edited, $pages, $request) {
		[$wrapper] = $getInput();
		$name = $wrapper->attr('name');
		$wrapper->processInput($request([$name => $value, "{$name}__disabled" => $disabled]));
		$edited->set('pmss_test_reference', $wrapper->attr('value'));
		$edited->save();
		$edited = $pages->getFresh($edited->id);
		$edited->of(false);
		return array_map(fn($error) => (string) $error, array_merge($wrapper->getErrors(true), $wrapper->getInputfield()->getErrors(true)));
	};
	/** Send a request of the dialog */
	$ask = function(string $action, array $values = []) use($getInput, $request) {
		[, $input] = $getInput();
		preg_match('/data-settings="([^"]+)"/', $input->render(), $match);
		$values += ['settings' => html_entity_decode($match[1])];
		return $input->handleRequest($request([InputfieldPageModalSearchAndSelect::requestName => $action] + $values));
	};
	$ids = fn(array $answer) => array_column($answer['items'], 'id');
	$edited->of(false);

	// Registration
	$check('input is offered for page fields', true, in_array(MODULE, $modules->getConfig('InputfieldPage', 'inputfieldClasses'), true));

	// Selection and order
	$check('selection is accepted', [], $submit("$beta->id,$alpha->id"));
	$check('order is stored', "$beta->id|$alpha->id", (string) $edited->pmss_test_reference);
	$submit("$alpha->id,$gamma->id,$beta->id");
	$check('new order is stored', "$alpha->id|$gamma->id|$beta->id", (string) $edited->pmss_test_reference);

	// Entries that are switched off
	$submit("$alpha->id,$gamma->id,$beta->id", "$gamma->id");
	[, $input] = $getInput();
	$check('switched off entry is not part of the value', "$alpha->id|$beta->id", (string) $edited->pmss_test_reference);
	$check('switched off entry keeps its position', [$gamma->id => 1], $input->getDisabled($edited, 'pmss_test_reference'));
	$check('selectors do not find the switched off entry', 0, $pages->count("pmss_test_reference=$gamma->id, include=all"));
	$check('selectors find active entries', 1, $pages->count("pmss_test_reference=$alpha->id, include=all"));
	$check('switched off pages are available', (string) $gamma->id, (string) $input->getDisabledPages($edited, 'pmss_test_reference'));
	$markup = $input->render();
	$check('list shows all entries in order', true, strpos($markup, "value='$alpha->id,$gamma->id,$beta->id'") !== false);
	$check('list marks the switched off entry', 1, substr_count($markup, 'pmss-item pmss-off'));
	$check('titles are escaped', false, strpos($markup, '<b>blue') !== false);
	$submit("$beta->id,$alpha->id,$gamma->id", "$gamma->id");
	$check('switched off entry can be moved', [$gamma->id => 2], $input->getDisabled($edited, 'pmss_test_reference'));
	$copy = $pages->clone($edited);
	$check('copies of the page keep switched off entries', [$gamma->id => 2], $input->getDisabled($copy, 'pmss_test_reference'));
	$submit("$beta->id,$gamma->id,$alpha->id");
	$check('entry can be switched on again', "$beta->id|$gamma->id|$alpha->id", (string) $edited->pmss_test_reference);
	$check('nothing is left behind', null, $edited->meta(InputfieldPageModalSearchAndSelect::metaName));
	$input->setDisabled($edited, 'pmss_test_reference', [$gamma->id => 0]);
	[, $input] = $getInput();
	$check('an active page is never shown twice', 1, substr_count($input->render(), "data-id='$gamma->id'"));
	$input->setDisabled($edited, 'pmss_test_reference', []);
	$submit('');
	$check('selection can be emptied', 0, $edited->pmss_test_reference->count());

	// Pages that do not match the rules
	$check('page outside of the parent is rejected', 1, count($submit("$alpha->id,$outside->id")));
	$check('valid pages are still stored', (string) $alpha->id, (string) $edited->pmss_test_reference);
	$check('page with another template is rejected', 1, count($submit("$alpha->id,$subfolder->id")));
	$check('unpublished page is rejected', 1, count($submit("$alpha->id,$draft->id")));
	$check('invalid page cannot be added as switched off', 1, count($submit("$alpha->id,$outside->id", "$outside->id")));
	$check('invalid page is not stored as switched off', [], $input->getDisabled($edited, 'pmss_test_reference'));

	// Form without this input
	[$wrapper, $input] = $getInput();
	$input->processInput($request([]));
	$check('missing input changes nothing', [$alpha->id], $input->attr('value'));

	// Tree
	$tree = $ask('tree', ['parent' => 0, 'start' => 0]);
	$check('tree starts at the parent', $folder->id, $tree['root']['id']);
	$check('start of the tree is locked', false, $tree['root']['selectable']);
	$check('tree contains all children', [$alpha->id, $beta->id, $subfolder->id, $draft->id, $hidden->id], $ids($tree));
	$check('only matching pages can be selected', [true, true, false, false, true], array_column($tree['items'], 'selectable'));
	$check('tree opens pages', [$gamma->id], $ids($ask('tree', ['parent' => $subfolder->id])));
	$check('pages outside of the tree cannot be opened', true, isset($ask('tree', ['parent' => 1])['error']));
	$field->set('modalPageSize', 5);
	$field->set('treeRootId', 1);
	$home = $ask('tree', ['parent' => 0]);
	$check('start of the tree can be configured', 1, $home['root']['id']);
	$check('trash and admin are not part of the tree', [], array_intersect($ids($home), [$wire->config->trashPageID, $wire->config->adminRootPageID]));
	$field->set('treeRootId', 0);

	// Search
	$check('search finds parts of words in any order', [$alpha->id], $ids($ask('search', ['query' => 'cycle red'])));
	$check('search respects the parent', [$alpha->id, $beta->id], $ids($ask('search', ['query' => 'bicycle'])));
	$check('search finds deeper levels', [$gamma->id], $ids($ask('search', ['query' => 'gamma'])));
	$check('search finds the ID', [$gamma->id], $ids($ask('search', ['query' => (string) $gamma->id])));
	$check('search shows the parents', 'Folder › Subfolder', $ask('search', ['query' => 'gamma'])['items'][0]['path']);
	$check('search without result', 0, $ask('search', ['query' => 'does not exist'])['total']);
	$check('special characters are harmless', [], $ids($ask('search', ['query' => '", id>0, title%="'])));
	foreach(InputfieldPageModalSearchAndSelect::searchOperators as $operator) {
		$field->set('modalSearchOperator', $operator);
		$check("search operator $operator", [$gamma->id], $ids($ask('search', ['query' => 'Gamma green car'])));
	}
	$field->set('modalSearchOperator', '%=');
	$field->set('modalSearchFields', 'title does_not_exist name');
	$check('unknown search fields are skipped', [$gamma->id], $ids($ask('search', ['query' => 'gamma'])));

	// Selector, limits and unpublished pages
	$field->set('findPagesSelector', 'title%=bicycle, sort=-title, limit=1');
	$check('limit of the selector is ignored, its order is used', [$beta->id, $alpha->id], $ids($ask('search', ['query' => 'bicycle'])));
	$check('selector locks pages in the tree', [true, true, false, false, false], array_column($ask('tree')['items'], 'selectable'));
	$field->set('findPagesSelector', '');
	$field->set('allowUnpub', 1);
	$check('unpublished pages can be allowed', [$draft->id], $ids($ask('search', ['query' => 'draft'])));
	$field->set('allowUnpub', 0);
	$hook = $wire->addHookAfter(MODULE . '::selectableSelector', function(HookEvent $event) use($gamma) { $event->return .= ", id=$gamma->id"; });
	$check('hook changes the selectable pages', [], $ids($ask('search', ['query' => 'alpha'])));
	$wire->removeHook($hook);

	// Labels
	$field->set('labelFieldName', '{parent.title}: {title}');
	$labels = array_column($ask('tree')['items'], 'label', 'id');
	$check('label format is used for selectable pages only', ['Folder: Alpha red bicycle', 'Subfolder'], [$labels[$alpha->id], $labels[$subfolder->id]]);
	$field->set('labelFieldName', 'title');

	// Requests run with output formatting, which converts special characters in titles
	$subfolder->setAndSave('title', 'Salt & Pepper');
	$pages->uncacheAll();
	$pages->setOutputFormatting(true);
	$titles = array_column($ask('tree')['items'], 'label', 'id');
	$found = $ask('search', ['query' => 'gamma'])['items'];
	$blue = $ask('search', ['query' => 'blue'])['items'][0]['label'];
	$pages->setOutputFormatting(false);
	$check('titles of locked pages are not encoded', 'Salt & Pepper', $titles[$subfolder->id]);
	$check('titles of parents are not encoded', 'Folder › Salt & Pepper', $found[0]['path']);
	$check('titles of selectable pages are complete', 'Beta <b>blue</b> bicycle', $blue);
	$subfolder->setAndSave('title', 'Subfolder');

	// Label of the button and title of the dialog
	$getLabels = function() use($getInput) {
		$markup = $getInput()[1]->render();
		preg_match('/pmss-open .*?<\/i>\s*(.*?)<\/button>/s', $markup, $button);
		preg_match('/data-texts="([^"]+)"/', $markup, $texts);
		return [html_entity_decode($button[1] ?? ''), json_decode(html_entity_decode($texts[1]), true)['title']];
	};
	$standard = $getLabels();
	$check('button and dialog have the same standard label', true, $standard[0] !== '' && $standard[0] === $standard[1]);
	$field->set('selectLabel', 'Select cars & bikes');
	$check('label can be configured', ['Select cars & bikes', 'Select cars & bikes'], $getLabels());
	$otherLanguage = null;
	if($wire->languages) foreach($wire->languages as $language) if(!$language->isDefault()) $otherLanguage = $language;
	if($otherLanguage) {
		$userLanguage = $wire->user->language;
		$wire->user->setQuietly('language', $otherLanguage);
		$check('label falls back to the default language', 'Select cars & bikes', $getLabels()[0]);
		$field->set("selectLabel$otherLanguage->id", 'Other language');
		$check('label can be translated', ['Other language', 'Other language'], $getLabels());
		$wire->user->setQuietly('language', $userLanguage);
	}
	$field->set('selectLabel', '');
	$check('empty label shows the standard label', $standard, $getLabels());

	// Paging
	for($number = 1; $number <= 7; $number++) $createPage('pmss_test_item', $subfolder, "Number $number");
	$first = $ask('tree', ['parent' => $subfolder->id]);
	$check('tree is loaded in steps', [5, 5], [count($first['items']), $first['next']]);
	$second = $ask('tree', ['parent' => $subfolder->id, 'start' => 5]);
	$check('last step has the rest', [3, 0], [count($second['items']), $second['next']]);
	$check('search is loaded in steps', 2, count($ask('search', ['query' => 'number', 'start' => 5])['items']));

	// Protection of the rules
	[, $input] = $getInput();
	preg_match('/data-settings="([^"]+)"/', $input->render(), $match);
	[$text, $signature] = explode('.', $match[1]);
	$rules = json_decode(base64_decode($text), true);
	$rules['parent'] = 0;
	$check('changed rules are rejected', true, isset($ask('tree', ['settings' => base64_encode(json_encode($rules)) . ".$signature"])['error']));
	$check('missing rules are rejected', true, isset($ask('tree', ['settings' => ''])['error']));
	$current = $wire->user;
	$wire->users->setCurrentUser($wire->users->getGuestUser());
	$check('rules of another user are rejected', true, isset($input->handleRequest($request(['settings' => $match[1]]))['error']));
	$wire->users->setCurrentUser($current);

	// Single page
	$field->set('derefAsPage', 2);
	$field->save();
	$edited = $pages->getFresh($edited->id);
	$edited->of(false);
	$submit("$beta->id,$alpha->id");
	$check('single field stores one page', $beta->id, $edited->pmss_test_reference->id);
	[, $input] = $getInput();
	$check('single field has no switch', false, strpos($input->render(), 'pmss-toggle') !== false);
	$submit('');
	$check('single field can be emptied', 0, $edited->pmss_test_reference->id);
	$field->setArray(['required' => 1, 'defaultValue' => $alpha->id]);
	[, $input] = $getInput();
	$check('required field starts with its default', true, strpos($input->render(), "value='$alpha->id'") !== false);

	// Use in a form without a field
	$input = $modules->get(MODULE);
	$input->attr('name', 'own_input');
	$input->template_id = $itemTemplate->id;
	$input->attr('value', $pages->newPageArray()->add($alpha)->add($gamma));
	$check('own form accepts a PageArray', [$alpha->id, $gamma->id], $input->attr('value'));
	$check('own form has no switch without storage', false, strpos($input->render(), 'pmss-toggle') !== false);
	$input->processInput($request(['own_input' => "$gamma->id,$outside->id,1"]));
	$check('own form checks the pages', [$gamma->id, $outside->id], $input->attr('value'));
	$input->disabledValue = [$beta->id => 0];
	$check('own form can switch off entries itself', true, strpos($input->render(), "value='$beta->id,$gamma->id,$outside->id'") !== false);
	$input->processInput($request(['own_input' => "$gamma->id,$beta->id", 'own_input__disabled' => "$gamma->id"]));
	$check('own form gets the switched off entries', [[$beta->id], [$gamma->id => 0]], [$input->attr('value'), $input->disabledValue]);
	$input->maxSelectedItems = 2;
	$input->processInput($request(['own_input' => "$gamma->id,$beta->id,$alpha->id"]));
	$check('highest number is respected', [$gamma->id, $beta->id], $input->attr('value'));
} catch(\Throwable $error) {
	$failed++;
	echo get_class($error) . ": {$error->getMessage()} in {$error->getFile()}:{$error->getLine()}\n{$error->getTraceAsString()}\n";
} finally {
	$cleanUp();
}
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
