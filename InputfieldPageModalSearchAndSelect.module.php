<?php namespace ProcessWire;

/**
 * Page Modal Search And Select
 *
 * Input for page reference fields. The selected pages are a sortable list. A dialog with the page tree and a
 * search adds or removes pages. Entries can be switched off without losing them.
 *
 * How the parts work together:
 *
 * 1. render() prints the list, two hidden inputs and a signed copy of the selection rules (the "token").
 * 2. The script opens the dialog and sends the token to the current admin page, see handleRequest().
 * 3. The signature proves that the rules come from this module, so nobody can widen them in the browser.
 * 4. processInput() reads the order and the switched off entries, and checks new pages against the rules.
 *
 * Entries that are switched off are not part of the field value. They are kept in the meta data of the edited page.
 * Therefore templates, selectors and the API only ever see active pages, without any additional code.
 *
 * Copyright 2026 by David Karich, MIT License
 *
 * @property int $parent_id Only pages below this page can be selected, it is also the default root of the tree
 * @property int $template_id Template of the pages that can be selected
 * @property array $template_ids Several templates of the pages that can be selected
 * @property string $findPagesSelector Selector for the pages that can be selected
 * @property string $labelFieldName Field for the labels, or a format like "{parent.title}: {title}"
 * @property int|bool $allowUnpub Can unpublished pages be selected?
 * @property int $maxSelectedItems Highest number of pages, 0 for no limit, 1 for a single page
 * @property int $treeRootId Page at which the tree starts, 0 for the parent or the home page
 * @property string $modalSearchFields Names of the fields to search in, separated by spaces
 * @property string $modalSearchOperator Selector operator of the search
 * @property int $modalPageSize Number of pages that are loaded at once
 * @property string $selectLabel Label of the button and title of the dialog, empty for the standard label
 * @property int|bool $allowDisable Can entries be switched off?
 * @property array|null $disabledValue Entries that are switched off as page ID => position. Only needed without a page field
 * @property string|int $defaultValue Page that is preselected if the field is required and empty
 *
 * @method string selectableSelector($selector, Page $page, ?Field $field = null) Hook to change which pages can be selected
 * @method string pageLabel(Page $page) Hook to change the label of a page
 *
 */
class InputfieldPageModalSearchAndSelect extends Inputfield
	implements InputfieldHasArrayValue, InputfieldHasSortableValue, InputfieldPageListSelection {

	/**
	 * Name of the request variable that selects an action of the dialog
	 *
	 */
	const requestName = 'pageModalSearchAndSelect';

	/**
	 * Key of the entries that are switched off in the meta data of a page
	 *
	 */
	const metaName = 'InputfieldPageModalSearchAndSelect';

	/**
	 * Operators that are offered for the search
	 *
	 */
	const searchOperators = array('%=', '*=', '~=', '^=', '=');

	/**
	 * Has the hook for the requests of the dialog been added? There can be many instances, but one hook is enough.
	 *
	 * @var bool
	 *
	 */
	protected static $isConnected = false;

	/**
	 * Get module information
	 *
	 * The module is only loaded automatically in the admin, where it answers the requests of the dialog.
	 *
	 * @return array
	 *
	 */
	public static function getModuleInfo() {
		return array(
			'title' => __('Page Modal Search And Select', __FILE__),
			'summary' => __('Sortable page references that are selected in a dialog with page tree and search. Entries can be switched off without removing them.', __FILE__),
			'version' => '1.1.0',
			'author' => 'David Karich',
			'href' => 'https://github.com/flipzoom/InputfieldPageModalSearchAndSelect',
			'icon' => 'sitemap',
			'singular' => false,
			'autoload' => 'template=admin',
			'requires' => array('ProcessWire>=3.0.200', 'PHP>=8.0', 'InputfieldPage'),
		);
	}

	/**
	 * Set the default settings
	 *
	 */
	public function init() {
		parent::init();
		$this->setArray(array(
			'parent_id' => 0,
			'template_id' => 0,
			'template_ids' => array(),
			'findPagesSelector' => '',
			'labelFieldName' => 'title',
			'allowUnpub' => 0,
			'maxSelectedItems' => 0,
			'treeRootId' => 0,
			'modalSearchFields' => 'title name',
			'modalSearchOperator' => '%=',
			'modalPageSize' => 50,
			'selectLabel' => '',
			'allowDisable' => 1,
			'disabledValue' => null,
			'defaultValue' => '',
		));
		$this->attr('value', array());
	}

	/**
	 * Connect the module with the admin: settings of page fields and requests of the dialog
	 *
	 */
	public function ready() {
		if(self::$isConnected) return;
		self::$isConnected = true;
		$this->wire()->addHookAfter('InputfieldPage::getConfigInputfields', $this, 'hookFieldSettings');
		$action = $this->wire()->input->post(self::requestName);
		if(!is_string($action) || !$this->wire()->config->ajax) return;
		// Answering instead of the page means that ProcessWire has already checked the access to this admin page.
		// Hooks from /site/ready.php exist at this point as well.
		$this->wire()->addHookBefore('Page::render', $this, 'hookDialogRequest');
	}

	/**
	 * Hook after InputfieldPage::getConfigInputfields: remove a hint that is wrong for this input
	 *
	 * ProcessWire tells for all inputs with a page tree that only the parent limits the selectable pages. This input
	 * respects templates and selectors as well, so the hint is only shown for the other inputs.
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookFieldSettings(HookEvent $event) {
		$inputfields = $event->return; /** @var InputfieldWrapper $inputfields */
		foreach($inputfields->children() as $inputfield) {
			$condition = (string) $inputfield->showIf;
			if(!$inputfield instanceof InputfieldMarkup || strpos($condition, 'inputfield=') !== 0) continue;
			$classes = explode('|', substr($condition, strlen('inputfield=')));
			$inputfield->showIf = 'inputfield=' . implode('|', array_diff($classes, array($this->className())));
		}
	}

	/**
	 * Hook before Page::render: answer a request of the dialog instead of showing the admin page
	 *
	 * @param HookEvent $event
	 *
	 */
	public function hookDialogRequest(HookEvent $event) {
		$page = $event->object; /** @var Page $page */
		if($page->template->name !== 'admin' || !$this->wire()->user->isLoggedin()) return;
		$answer = $this->handleRequest($this->wire()->input->post);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		if(isset($answer['error'])) http_response_code(403);
		$event->replace = true;
		$event->return = json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	}

	/*** VALUE **************************************************************************************************/

	/**
	 * Set an attribute. The value is always stored as list of page IDs.
	 *
	 * @param string|array $key
	 * @param mixed $value
	 * @return Inputfield
	 *
	 */
	public function setAttribute($key, $value) {
		if($key === 'value') $value = $this->toPageIDs($value);
		return parent::setAttribute($key, $value);
	}

	/**
	 * Convert all common notations of page references to a list of page IDs without duplicates
	 *
	 * @param Page|PageArray|array|string|int|null $value
	 * @return int[]
	 *
	 */
	protected function toPageIDs($value) {
		if($value instanceof Page) $value = array($value->id);
		else if($value instanceof PageArray) $value = $value->explode('id');
		else if(!is_array($value)) $value = preg_split('/[^0-9]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
		$ids = array();
		foreach($value as $item) {
			$id = (int) (string) $item;
			if($id > 0) $ids[$id] = $id;
		}
		return array_values($ids);
	}

	/**
	 * Is no active page selected?
	 *
	 * @return bool
	 *
	 */
	public function isEmpty() {
		return !count($this->attr('value'));
	}

	/**
	 * Is only one page allowed?
	 *
	 * @return bool
	 *
	 */
	protected function isSingle() {
		return (int) $this->maxSelectedItems === 1;
	}

	/*** SWITCHED OFF ENTRIES ***********************************************************************************/

	/**
	 * Get the page that is being edited, which is also the page that stores the entries that are switched off
	 *
	 * @return Page NullPage if the input is not used for a saved page
	 *
	 */
	protected function getEditedPage() {
		// The input is usually wrapped by InputfieldPage, which knows the page. Items of repeaters are pages as well.
		$page = $this->hasInputfield instanceof Inputfield ? $this->hasInputfield->hasPage : null;
		if(!$page) $page = $this->hasPage;
		return $page instanceof Page && $page->id ? $page : $this->wire()->pages->newNullPage();
	}

	/**
	 * Can entries be switched off here?
	 *
	 * This needs several entries and a place to store them: a page with a field, or the property disabledValue.
	 *
	 * @return bool
	 *
	 */
	protected function canDisable() {
		if(!$this->allowDisable || $this->isSingle()) return false;
		return is_array($this->disabledValue) || ($this->hasField instanceof Field && $this->getEditedPage()->id);
	}

	/**
	 * Get the entries of a field that are switched off
	 *
	 * @param Page $page Page with the field
	 * @param Field|string|int $field Field, or its name or ID
	 * @return int[] Page ID => position in the complete list
	 *
	 */
	public function getDisabled(Page $page, $field) {
		if(!$page->id) return array();
		if(!$field instanceof Field) $field = $this->wire()->fields->get($field);
		$stored = $page->meta(self::metaName);
		if(!$field || !is_array($stored) || empty($stored[$field->id])) return array();
		$disabled = array();
		foreach((array) $stored[$field->id] as $id => $position) $disabled[(int) $id] = (int) $position;
		return $disabled;
	}

	/**
	 * Get the pages of a field that are switched off
	 *
	 * @param Page $page Page with the field
	 * @param Field|string|int $field Field, or its name or ID
	 * @return PageArray
	 *
	 */
	public function getDisabledPages(Page $page, $field) {
		$ids = array_keys($this->getDisabled($page, $field));
		return $ids ? $this->wire()->pages->getById($ids) : $this->wire()->pages->newPageArray();
	}

	/**
	 * Store the entries of a field that are switched off
	 *
	 * This does not change the value of the field. Remove the pages from the field value as well.
	 *
	 * @param Page $page Page with the field
	 * @param Field|string|int $field Field, or its name or ID
	 * @param int[] $disabled Page ID => position in the complete list, empty array to remove all
	 *
	 */
	public function setDisabled(Page $page, $field, array $disabled) {
		if(!$field instanceof Field) $field = $this->wire()->fields->get($field);
		if(!$page->id || !$field) return;
		$stored = $page->meta(self::metaName);
		if(!is_array($stored)) $stored = array();
		if($disabled) $stored[$field->id] = $disabled; else unset($stored[$field->id]);
		// Pages without such entries need no row in the database.
		if($stored) $page->meta()->set(self::metaName, $stored); else $page->meta()->remove(self::metaName);
	}

	/**
	 * Get the entries of this input that are switched off
	 *
	 * @return int[] Page ID => position in the complete list
	 *
	 */
	protected function getCurrentDisabled() {
		if(!$this->canDisable()) return array();
		$disabled = is_array($this->disabledValue) ? $this->disabledValue : $this->getDisabled($this->getEditedPage(), $this->hasField);
		// A page may have been added again with the API in the meantime. Then it is active.
		$disabled = array_diff_key($disabled, array_flip($this->attr('value')));
		asort($disabled);
		return $disabled;
	}

	/*** RULES FOR THE SELECTION ********************************************************************************/

	/**
	 * Collect everything the dialog needs to find pages
	 *
	 * @return array
	 *
	 */
	protected function getRules() {
		$templateIDs = is_array($this->template_ids) ? $this->template_ids : array();
		if($this->template_id) $templateIDs[] = $this->template_id;
		$field = $this->hasField instanceof Field ? $this->hasField : null;
		return array(
			'user' => $this->wire()->user->id,
			'page' => $this->getEditedPage()->id,
			'field' => $field ? $field->id : 0,
			'parent' => (int) (is_array($this->parent_id) ? reset($this->parent_id) : $this->parent_id),
			'root' => (int) $this->treeRootId,
			'templates' => array_values(array_unique(array_map('intval', $templateIDs))),
			'selector' => (string) $this->findPagesSelector,
			'label' => (string) $this->labelFieldName,
			'unpublished' => $this->allowUnpub ? 1 : 0,
			'fields' => (string) $this->modalSearchFields,
			'operator' => (string) $this->modalSearchOperator,
			'size' => max(5, min(500, (int) $this->modalPageSize)),
		);
	}

	/**
	 * Convert rules to a signed text for the browser
	 *
	 * @param array $rules
	 * @return string
	 *
	 */
	protected function signRules(array $rules) {
		$text = base64_encode(json_encode($rules));
		return "$text." . $this->getSignature($text);
	}

	/**
	 * Read rules from a signed text
	 *
	 * @param string $token
	 * @return array|null Null if the text was changed or belongs to another user
	 *
	 */
	protected function readRules($token) {
		$parts = explode('.', $token);
		if(count($parts) !== 2 || !hash_equals($this->getSignature($parts[0]), $parts[1])) return null;
		$rules = json_decode((string) base64_decode($parts[0]), true);
		if(!is_array($rules) || $rules['user'] !== $this->wire()->user->id) return null;
		return $rules;
	}

	/**
	 * Calculate the signature of a text with the secret salt of this installation
	 *
	 * @param string $text
	 * @return string
	 *
	 */
	protected function getSignature($text) {
		return hash_hmac('sha256', self::metaName . $text, (string) $this->wire()->config->userAuthSalt);
	}

	/**
	 * Build the selector that finds all pages that can be selected
	 *
	 * @param array $rules
	 * @param bool $isSorted Keep the sort order of the configured selector?
	 * @return string
	 *
	 */
	protected function buildSelector(array $rules, $isSorted = false) {
		$parts = array();
		$selector = trim($rules['selector'], ', ');
		if(preg_match('/\b(limit|start|sort)=/', $selector)) {
			// A limit would hide valid pages and paging has its own values. The order only matters for lists.
			$selectors = $this->wire(new Selectors($selector));
			foreach($selectors as $item) {
				$name = $item->field();
				if($name === 'limit' || $name === 'start' || ($name === 'sort' && !$isSorted)) $selectors->remove($item);
			}
			$selector = (string) $selectors;
		}
		if($selector !== '') $parts[] = $selector;
		if($rules['parent']) $parts[] = "has_parent=$rules[parent]";
		if($rules['templates']) $parts[] = 'templates_id=' . implode('|', $rules['templates']);
		if(!$parts) {
			// Without any restriction all pages of the website can be selected, but not those of the admin.
			$adminID = (int) $this->wire()->config->adminRootPageID;
			$parts[] = "id!=$adminID, has_parent!=$adminID";
		}
		// Same access rules as the other inputs for page references, unless the selector has its own.
		if(!preg_match('/\b(include|status)[=<>!]/', $selector)) $parts[] = 'include=' . ($rules['unpublished'] ? 'unpublished' : 'hidden');
		if(strpos($selector, 'check_access=') === false) $parts[] = 'check_access=0';
		// A page cannot refer to itself.
		if($rules['page']) $parts[] = "id!=$rules[page]";
		$page = $rules['page'] ? $this->wire()->pages->get($rules['page']) : $this->wire()->pages->newNullPage();
		$field = $rules['field'] ? $this->wire()->fields->get($rules['field']) : null;
		return $this->selectableSelector(implode(', ', $parts), $page, $field);
	}

	/**
	 * Hook to change which pages can be selected
	 *
	 * @param string $selector Selector for all pages that can be selected
	 * @param Page $page Page that is being edited, or a NullPage
	 * @param Field|null $field Field of the input, if there is one
	 * @return string
	 *
	 */
	protected function ___selectableSelector($selector, Page $page, ?Field $field = null) {
		return $selector;
	}

	/**
	 * Reduce page IDs to those that can be selected
	 *
	 * One query checks all pages together, so long lists stay fast.
	 *
	 * @param int[] $ids
	 * @param array $rules
	 * @return int[] Page ID => page ID
	 *
	 */
	protected function filterSelectable(array $ids, array $rules) {
		if(!$ids) return array();
		$found = $this->wire()->pages->findIDs($this->buildSelector($rules) . ', id=' . implode('|', $ids));
		$selectable = array();
		foreach($found as $id) $selectable[(int) $id] = (int) $id;
		return $selectable;
	}

	/*** DATA OF PAGES ******************************************************************************************/

	/**
	 * Get the label of a page as plain text
	 *
	 * @param Page $page
	 * @return string
	 *
	 */
	protected function ___pageLabel(Page $page) {
		$name = (string) $this->labelFieldName;
		if($name === '' || $name === '.' || $name === 'title') return $this->getTitle($page);
		if(strpos($name, '{') !== false) $label = $page->getText($name, true, false);
		else $label = (string) $page->get($name);
		$label = trim($this->wire()->sanitizer->markupToLine((string) $label));
		return $label === '' ? $this->getTitle($page) : $label;
	}

	/**
	 * Get the title of a page as plain text in the language of the user
	 *
	 * The formatted title already contains HTML entities, which would become visible after another conversion.
	 *
	 * @param Page $page
	 * @return string Name of the page if it has no title
	 *
	 */
	protected function getTitle(Page $page) {
		$title = trim((string) $page->getUnformatted('title'));
		return $title === '' ? (string) $page->name : $title;
	}

	/**
	 * Collect everything that the list and the dialog show about a page
	 *
	 * @param Page $page
	 * @param bool $isSelectable
	 * @return array
	 *
	 */
	protected function describePage(Page $page, $isSelectable = true) {
		// The names of the parents tell pages with the same title apart. The home page is always the same.
		$names = array();
		foreach($page->parents() as $parent) if($parent->id > 1) $names[] = $this->getTitle($parent);
		return array(
			'id' => $page->id,
			// The label format is made for pages that can be selected. Other pages of the tree show their title.
			'label' => $isSelectable ? $this->pageLabel($page) : $this->getTitle($page),
			'path' => implode(' › ', $names),
			'template' => (string) $page->template->getLabel(),
			'hidden' => $page->isHidden(),
			'unpublished' => $page->isUnpublished(),
			'selectable' => (bool) $isSelectable,
			'children' => (int) $page->numChildren,
			'edit' => $page->editable() ? $page->editUrl() : '',
		);
	}

	/*** REQUESTS OF THE DIALOG *********************************************************************************/

	/**
	 * Answer a request of the dialog
	 *
	 * @param WireInputData $input
	 * @return array Contains the key "error" if the request is not valid
	 *
	 */
	public function handleRequest(WireInputData $input) {
		$rules = $this->readRules((string) $input->get('settings'));
		if(!$rules) return array('error' => $this->_('Please reload the page and try again.'));
		$this->labelFieldName = $rules['label'];
		$start = max(0, (int) $input->get('start'));
		if($input->get(self::requestName) === 'search') return $this->findBySearch($rules, (string) $input->get('query'), $start);
		return $this->findInTree($rules, (int) $input->get('parent'), $start);
	}

	/**
	 * Get the children of a page for the tree
	 *
	 * Pages that cannot be selected are part of the answer, because they lead to other pages.
	 *
	 * @param array $rules
	 * @param int $parentID Page to open, 0 for the start of the tree
	 * @param int $start Number of children that the dialog already has
	 * @return array
	 *
	 */
	protected function findInTree(array $rules, $parentID, $start) {
		$pages = $this->wire()->pages;
		$config = $this->wire()->config;
		// The tree starts at the configured page, else at the parent of the selectable pages, else at the home page.
		$root = $pages->get($rules['root'] ?: ($rules['parent'] ?: 1));
		if(!$root->id) $root = $pages->get(1);
		$parent = $parentID ? $pages->get($parentID) : $root;
		// Nobody can open pages outside of the tree.
		if(!$parent->id || $parent->isTrash() || ($parent->id !== $root->id && !$parent->parents()->has($root))) {
			return array('error' => $this->_('This page is not part of the tree.'));
		}
		// Without own order the children appear exactly as in the page tree of the admin.
		$hidden = "$config->trashPageID|$config->adminRootPageID";
		$children = $parent->children("include=unpublished, check_access=0, id!=$hidden, start=$start, limit=$rules[size]");
		$selectable = $this->filterSelectable(array_merge(array($parent->id), $children->explode('id')), $rules);
		$items = array();
		foreach($children as $child) {
			// Users only see pages that they see in the page tree as well, or that the field offers to them.
			if(!isset($selectable[$child->id]) && !$child->listable()) continue;
			$items[] = $this->describePage($child, isset($selectable[$child->id]));
		}
		$answer = array('items' => $items, 'next' => $this->getNext($start, $rules['size'], $children->getTotal()));
		if(!$parentID) $answer['root'] = $this->describePage($parent, isset($selectable[$parent->id]));
		return $answer;
	}

	/**
	 * Find selectable pages by words
	 *
	 * @param array $rules
	 * @param string $query Text from the search field
	 * @param int $start Number of results that the dialog already has
	 * @return array
	 *
	 */
	protected function findBySearch(array $rules, $query, $start) {
		$sanitizer = $this->wire()->sanitizer;
		$query = trim($sanitizer->text($query, array('maxLength' => 128)));
		if($query === '') return array('items' => array(), 'total' => 0, 'next' => 0);
		// The first search field is the one with the names, it gives the results a useful order.
		$selector = $this->buildSelector($rules, true);
		$fields = $this->getSearchFields($rules['fields']);
		$operator = in_array($rules['operator'], self::searchOperators, true) ? $rules['operator'] : '%=';
		// "Contains" finds the words in any order. The other operators look for the complete text.
		$texts = $operator === '%=' ? preg_split('/\s+/', $query) : array($query);
		foreach(array_slice($texts, 0, 8) as $number => $text) {
			$value = $sanitizer->selectorValue($text);
			if($value === '' || $value === '""') continue;
			// At least one field has to match. Named groups do not collide with groups of the configured selector.
			$group = "modalsearch$number";
			foreach($fields as $field) {
				// Columns of the table "pages" have no full text index.
				$fieldOperator = $field === 'name' && $operator !== '=' ? '%=' : $operator;
				$selector .= ", $group=($field$fieldOperator$value)";
			}
			if(ctype_digit($text)) $selector .= ", $group=(id=" . (int) $text . ')';
		}
		if(!preg_match('/\bsort=/', $selector)) $selector .= ', sort=' . reset($fields);
		$results = $this->wire()->pages->find("$selector, start=$start, limit=$rules[size]");
		$items = array();
		foreach($results as $page) $items[] = $this->describePage($page);
		$total = $results->getTotal();
		return array('items' => $items, 'total' => $total, 'next' => $this->getNext($start, $rules['size'], $total));
	}

	/**
	 * Get the start of the next block
	 *
	 * @param int $start
	 * @param int $size
	 * @param int $total
	 * @return int 0 if there is nothing left
	 *
	 */
	protected function getNext($start, $size, $total) {
		return $start + $size < $total ? $start + $size : 0;
	}

	/**
	 * Read the names of the search fields and skip those that do not exist
	 *
	 * @param string $names Names separated by spaces, commas or pipes
	 * @return string[]
	 *
	 */
	protected function getSearchFields($names) {
		$found = array();
		foreach(preg_split('/[\s,|]+/', $names, -1, PREG_SPLIT_NO_EMPTY) as $name) {
			if(!preg_match('/^[_a-zA-Z][_a-zA-Z0-9]*(\.[_a-zA-Z0-9]+)?$/', $name)) continue;
			if($name === 'name' || $this->wire()->fields->get(strtok($name, '.'))) $found[$name] = $name;
		}
		return $found ? array_values($found) : array('name');
	}

	/*** OUTPUT *************************************************************************************************/

	/**
	 * Load scripts for the edit window and for sorting on touch screens
	 *
	 * @param Inputfield|null $parent
	 * @param bool $renderValueMode
	 * @return bool
	 *
	 */
	public function renderReady(?Inputfield $parent = null, $renderValueMode = false) {
		/** @var JqueryUI $jqueryUI */
		$jqueryUI = $this->wire()->modules->get('JqueryUI');
		$jqueryUI->use('modal');
		$jqueryUI->use('touch');
		return parent::renderReady($parent, $renderValueMode);
	}

	/**
	 * Get the label of the button, which is also the title of the dialog
	 *
	 * Order: configured label in the language of the user, configured label in the default language, standard label.
	 *
	 * @return string
	 *
	 */
	protected function getSelectLabel() {
		$language = $this->wire()->languages ? $this->wire()->user->language : null;
		// ProcessWire stores the texts of additional languages under the name of the setting with the ID of the language.
		$label = $language && !$language->isDefault() ? trim((string) $this->get("selectLabel$language->id")) : '';
		if($label === '') $label = trim((string) $this->selectLabel);
		if($label !== '') return $label;
		return $this->isSingle() ? $this->_('Select page') : $this->_('Select pages');
	}

	/**
	 * Get the texts for the script
	 *
	 * @return array
	 *
	 */
	protected function getTexts() {
		return array(
			'title' => $this->getSelectLabel(),
			'search' => $this->_('Search pages'),
			'clear' => $this->_('Clear search'),
			'close' => $this->_('Close'),
			'cancel' => $this->_('Cancel'),
			'apply' => $this->_('Apply'),
			'loading' => $this->_('Loading …'),
			'more' => $this->_('Load more'),
			'open' => $this->_('Show subpages'),
			'noChildren' => $this->_('No subpages'),
			'noResults' => $this->_('No pages found. Try fewer or other words.'),
			'results' => $this->_('Results: %d'),
			'selected' => $this->_('Selected: %d'),
			'selectAll' => $this->_('Select all shown'),
			'notSelectable' => $this->_('Cannot be selected'),
			'maximum' => $this->_('You can select up to %d pages.'),
			'failed' => $this->_('The pages could not be loaded.'),
			'retry' => $this->_('Try again'),
			'hidden' => $this->_('Hidden'),
			'unpublished' => $this->_('Unpublished'),
			'disable' => $this->_('Switch off'),
			'enable' => $this->_('Switch on'),
		);
	}

	/**
	 * Render the list of selected pages and the button for the dialog
	 *
	 * @return string
	 *
	 */
	public function ___render() {
		$sanitizer = $this->wire()->sanitizer;
		$disabled = $this->getCurrentDisabled();
		$ids = $this->attr('value');
		// Like a select, a required field without value starts with its default.
		if(!$ids && !$disabled && $this->required && $this->defaultValue) $ids = $this->toPageIDs($this->defaultValue);
		// Put the entries that are switched off back to their old position.
		foreach($disabled as $id => $position) array_splice($ids, max(0, $position), 0, array($id));

		$items = '';
		$order = array();
		foreach($ids as $id) {
			$page = $this->wire()->pages->get((int) $id);
			// Deleted pages disappear by themselves, also from the entries that are switched off.
			if(!$page->id || $page->isTrash()) continue;
			$order[] = $page->id;
			$items .= $this->renderItem($this->describePage($page), isset($disabled[$page->id]));
		}

		$name = $sanitizer->entities((string) $this->attr('name'));
		$id = $sanitizer->entities((string) $this->attr('id'));
		$attributes = array(
			'class' => 'pmss' . ($this->isSingle() ? ' pmss-single' : ''),
			'data-settings' => $this->signRules($this->getRules()),
			// The request goes to the current admin page, so the user is always allowed to use it.
			'data-url' => $this->getRequestUrl(),
			'data-maximum' => (int) $this->maxSelectedItems,
			'data-texts' => json_encode($this->getTexts(), JSON_UNESCAPED_UNICODE),
		);
		$out = '<div';
		foreach($attributes as $key => $value) $out .= " $key=\"" . $sanitizer->entities((string) $value) . '"';
		$blank = array('id' => 0, 'label' => '', 'path' => '', 'hidden' => false, 'unpublished' => false, 'edit' => '');
		return "$out>" .
			"<ul class='pmss-items'>$items</ul>" .
			"<p class='pmss-empty'>" . $sanitizer->entities($this->_('Nothing selected yet.')) . '</p>' .
			"<div class='pmss-actions'><button type='button' class='pmss-open ui-button ui-state-default ui-priority-secondary' aria-haspopup='dialog'>" .
			wireIconMarkup('folder-open') . ' ' . $sanitizer->entities($this->getSelectLabel()) . "</button><span class='pmss-count' aria-live='polite'></span></div>" .
			'<template>' . $this->renderItem($blank, false) . '</template>' .
			"<input type='hidden' class='pmss-value' id='$id' name='$name' value='" . implode(',', $order) . "'>" .
			"<input type='hidden' class='pmss-disabled' name='{$name}__disabled' value='" . implode(',', array_keys($disabled)) . "'>" .
			'</div>';
	}

	/**
	 * Get the address for the requests of the dialog
	 *
	 * @return string
	 *
	 */
	protected function getRequestUrl() {
		$page = $this->wire()->page;
		if($page && $page->id && $page->template->name === 'admin') return $page->url;
		return $this->wire()->config->urls->admin;
	}

	/**
	 * Render an entry of the list
	 *
	 * @param array $data Result of describePage()
	 * @param bool $isDisabled
	 * @return string
	 *
	 */
	protected function renderItem(array $data, $isDisabled) {
		$sanitizer = $this->wire()->sanitizer;
		$text = function($value) use($sanitizer) { return $sanitizer->entities((string) $value); };
		$button = function($class, $label, $icon, $attributes = '') use($text) {
			return "<button type='button' class='pmss-button $class' title='{$text($label)}' aria-label='{$text($label)}' $attributes>" . wireIconMarkup($icon) . '</button>';
		};
		$badge = function($class, $label, $isVisible) use($text) {
			return "<span class='pmss-badge $class'" . ($isVisible ? '' : ' hidden') . ">{$text($label)}</span>";
		};
		$out = "<li class='pmss-item" . ($isDisabled ? ' pmss-off' : '') . "' data-id='" . (int) $data['id'] . "'>";
		if(!$this->isSingle()) $out .= $button('pmss-handle', $this->_('Move: drag, or use the arrow keys'), 'arrows');
		$out .= "<span class='pmss-text'><span class='pmss-label'>{$text($data['label'])}</span><span class='pmss-path'>{$text($data['path'])}</span></span>" .
			$badge('pmss-badge-off', $this->_('Switched off'), $isDisabled) .
			$badge('pmss-badge-unpublished', $this->_('Unpublished'), $data['unpublished']) .
			$badge('pmss-badge-hidden', $this->_('Hidden'), $data['hidden']);
		if($this->canDisable()) {
			$label = $isDisabled ? $this->_('Switch on') : $this->_('Switch off');
			$out .= $button('pmss-toggle', $label, $isDisabled ? 'toggle-off' : 'toggle-on', "aria-pressed='" . ($isDisabled ? 'false' : 'true') . "'");
		}
		// ProcessWire opens links with this class in a window.
		$editUrl = $data['edit'] === '' ? '' : $data['edit'] . (strpos($data['edit'], '?') === false ? '?' : '&') . 'modal=1';
		$out .= "<a class='pmss-button pmss-edit pw-modal pw-modal-large' href='{$text($editUrl)}' title='{$text($this->_('Edit page'))}' aria-label='{$text($this->_('Edit page'))}'" . ($editUrl === '' ? ' hidden' : '') . '>' . wireIconMarkup('pencil') . '</a>';
		return $out . $button('pmss-remove', $this->_('Remove'), 'times') . '</li>';
	}

	/**
	 * Render the selected pages without inputs
	 *
	 * @return string
	 *
	 */
	public function ___renderValue() {
		$out = '';
		foreach($this->attr('value') as $id) {
			$page = $this->wire()->pages->get((int) $id);
			if($page->id) $out .= '<li>' . $this->wire()->sanitizer->entities($this->pageLabel($page)) . '</li>';
		}
		return $out === '' ? '' : "<ul class='pw-bullets'>$out</ul>";
	}

	/*** INPUT **************************************************************************************************/

	/**
	 * Read the selected pages, their order and the entries that are switched off
	 *
	 * @param WireInputData $input
	 * @return $this
	 *
	 */
	public function ___processInput(WireInputData $input) {
		$name = (string) $this->attr('name');
		$value = $input->get($name);
		// Nothing changes if the input was not part of the form.
		if($value === null || is_array($value)) return $this;

		$before = $this->attr('value');
		$disabledBefore = $this->getCurrentDisabled();
		$order = $this->toPageIDs((string) $value);

		// Existing entries may stay, also if the rules of the field became stricter. New ones have to match the rules.
		$known = array_merge($before, array_keys($disabledBefore));
		$added = array_diff($order, $known);
		$rejected = array_diff($added, $this->filterSelectable($added, $this->getRules()));
		if($rejected) {
			$order = array_values(array_diff($order, $rejected));
			$this->error(sprintf($this->_('These pages cannot be selected here: %s'), implode(', ', $rejected)));
		}

		// Split the list. The position of the entries that are switched off is kept for the next time.
		$disabledInput = $this->canDisable() ? $this->toPageIDs((string) $input->get("{$name}__disabled")) : array();
		$disabled = array_intersect_key(array_flip($order), array_flip($disabledInput));
		$active = array_values(array_diff($order, array_keys($disabled)));

		$maximum = (int) $this->maxSelectedItems;
		if($maximum > 0 && count($active) > $maximum) {
			$active = array_slice($active, 0, $maximum);
			if($maximum > 1) $this->error(sprintf($this->_('You can select up to %d pages.'), $maximum));
		}

		if($active !== $before) {
			$this->attr('value', $active);
			$this->trackChange('value');
		}
		if($disabled !== $disabledBefore) {
			if(is_array($this->disabledValue)) $this->disabledValue = $disabled;
			else if($this->canDisable()) $this->setDisabled($this->getEditedPage(), $this->hasField, $disabled);
			$this->trackChange('disabledValue');
		}
		return $this;
	}

	/*** SETTINGS ***********************************************************************************************/

	/**
	 * Get the settings of the field
	 *
	 * @return InputfieldWrapper
	 *
	 */
	public function ___getConfigInputfields() {
		$inputfields = parent::___getConfigInputfields();
		$modules = $this->wire()->modules;

		/** @var InputfieldText $field */
		$field = $modules->get('InputfieldText');
		$field->attr('name', 'selectLabel');
		$field->attr('value', $this->selectLabel);
		$field->label = $this->_('Label of the button');
		$field->description = $this->_('This text is also the title of the dialog, for example "Select categories".');
		$field->notes = $this->_('Empty: "Select pages", or "Select page" for a single page.');
		$field->icon = 'folder-open';
		$languages = $this->wire()->languages;
		if($languages) {
			$field->useLanguages = true;
			foreach($languages as $language) {
				if(!$language->isDefault()) $field->set("value$language->id", (string) $this->get("selectLabel$language->id"));
			}
		}
		$inputfields->add($field);

		/** @var InputfieldPageListSelect $field */
		$field = $modules->get('InputfieldPageListSelect');
		$field->attr('name', 'treeRootId');
		$field->attr('value', (int) $this->treeRootId);
		$field->label = $this->_('Start of the page tree');
		$field->description = $this->_('The tree in the dialog starts with this page. This does not change which pages can be selected.');
		$field->notes = $this->_('Empty: the parent of the selectable pages, or the home page.');
		$field->icon = 'sitemap';
		$inputfields->add($field);

		/** @var InputfieldText $field */
		$field = $modules->get('InputfieldText');
		$field->attr('name', 'modalSearchFields');
		$field->attr('value', $this->modalSearchFields);
		$field->label = $this->_('Fields to search');
		$field->description = $this->_('Names of the fields, separated by spaces. Text fields such as "body" are possible as well.');
		$field->notes = $this->_('The ID of a page is always found.');
		$field->columnWidth = 50;
		$field->icon = 'search';
		$inputfields->add($field);

		/** @var InputfieldSelect $field */
		$field = $modules->get('InputfieldSelect');
		$field->attr('name', 'modalSearchOperator');
		$field->label = $this->_('Search method');
		$field->description = $this->_('Full text methods are faster for long texts, but need complete words.');
		$field->addOption('%=', $this->_('Contains all words, also parts of words'));
		$field->addOption('*=', $this->_('Contains the phrase (full text)'));
		$field->addOption('~=', $this->_('Contains all complete words (full text)'));
		$field->addOption('^=', $this->_('Starts with the text'));
		$field->addOption('=', $this->_('Is exactly the text'));
		$field->attr('value', $this->modalSearchOperator);
		$field->required = true;
		$field->columnWidth = 50;
		$field->icon = 'search-plus';
		$inputfields->add($field);

		/** @var InputfieldInteger $field */
		$field = $modules->get('InputfieldInteger');
		$field->attr('name', 'modalPageSize');
		$field->attr('value', (int) $this->modalPageSize);
		$field->attr('min', 5);
		$field->attr('max', 500);
		$field->label = $this->_('Pages per step');
		$field->description = $this->_('So many pages are loaded at once in the tree and in the results.');
		$field->columnWidth = 50;
		$field->icon = 'list';
		$inputfields->add($field);

		/** @var InputfieldInteger $field */
		$field = $modules->get('InputfieldInteger');
		$field->attr('name', 'maxSelectedItems');
		$field->attr('value', (int) $this->maxSelectedItems);
		$field->attr('min', 0);
		$field->label = $this->_('Highest number of pages');
		$field->description = $this->_('0 means no limit. Fields for a single page always allow one page.');
		$field->columnWidth = 50;
		$field->icon = 'hashtag';
		$inputfields->add($field);

		/** @var InputfieldCheckbox $field */
		$field = $modules->get('InputfieldCheckbox');
		$field->attr('name', 'allowDisable');
		$field->attr('checked', $this->allowDisable ? 'checked' : '');
		$field->label = $this->_('Entries can be switched off');
		$field->description = $this->_('Entries that are switched off stay in the list, but are not part of the field value. The website does not show them.');
		$field->icon = 'toggle-on';
		$inputfields->add($field);

		return $inputfields;
	}

	/*** INSTALLATION *******************************************************************************************/

	/**
	 * Offer the input for page reference fields
	 *
	 */
	public function ___install() {
		$this->registerInput(true);
	}

	/**
	 * Remove the input from the page reference fields and delete the entries that are switched off
	 *
	 */
	public function ___uninstall() {
		$inputs = array($this->className(), '_' . $this->className());
		foreach($this->wire()->fields as $field) {
			// Without its input a field could not be edited any more.
			if($field->type instanceof FieldtypePage && in_array($field->get('inputfield'), $inputs, true)) {
				$field->set('inputfield', (int) $field->get('derefAsPage') ? 'InputfieldPageListSelect' : 'InputfieldPageListSelectMultiple');
				$field->save();
				$this->warning(sprintf($this->_('The field "%1$s" now uses the input %2$s.'), $field->name, $field->get('inputfield')));
			}
		}
		$this->registerInput(false);
		$query = $this->wire()->database->prepare('DELETE FROM pages_meta WHERE name=:name');
		$query->execute(array(':name' => self::metaName));
	}

	/**
	 * Add or remove this module in the list of inputs that InputfieldPage offers
	 *
	 * @param bool $isAvailable
	 *
	 */
	protected function registerInput($isAvailable) {
		$modules = $this->wire()->modules;
		$classes = $modules->getConfig('InputfieldPage', 'inputfieldClasses');
		if(!is_array($classes) || !$classes) $classes = $modules->get('InputfieldPage')->inputfieldClasses;
		$classes = array_values(array_diff($classes, array($this->className())));
		if($isAvailable) $classes[] = $this->className();
		$modules->saveConfig('InputfieldPage', 'inputfieldClasses', $classes);
	}
}
