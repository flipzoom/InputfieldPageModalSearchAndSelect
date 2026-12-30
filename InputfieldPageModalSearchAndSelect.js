/**
 * Page Modal Search And Select
 *
 * List of selected pages and dialog with page tree and search.
 *
 * Copyright 2026 by David Karich, MIT License
 */
(function($) {
	'use strict';

	/** Dialog that is open at the moment. There is never more than one. */
	let dialog = null;

	/**
	 * Create an element
	 *
	 * All texts are set as text and never as HTML, so titles of pages cannot contain active content.
	 */
	function create(tag, className, text, attributes) {
		const element = document.createElement(tag);
		if(className) element.className = className;
		if(text !== undefined && text !== null) element.textContent = text;
		Object.entries(attributes || {}).forEach(([name, value]) => element.setAttribute(name, value));
		return element;
	}

	/** Create an icon of the admin theme */
	function icon(name) {
		return create('i', 'fa fa-fw fa-' + name, null, { 'aria-hidden': 'true' });
	}

	/** Create a button with an optional icon */
	function createButton(className, text, iconName, label) {
		const button = create('button', className, null, { type: 'button' });
		if(iconName) button.append(icon(iconName));
		if(text) button.append((iconName ? ' ' : '') + text);
		if(label) {
			button.title = label;
			button.setAttribute('aria-label', label);
		}
		return button;
	}

	/** Texts of an input in the language of the user */
	function textsOf(field) {
		return JSON.parse(field.dataset.texts);
	}

	/*** LIST OF SELECTED PAGES ********************************************************************************/

	/**
	 * Write the list to the hidden inputs and update everything that depends on it
	 */
	function store(field) {
		const items = Array.from(field.querySelectorAll('.pmss-items > .pmss-item'));
		const input = field.querySelector('.pmss-value');
		const disabledInput = field.querySelector('.pmss-disabled');
		const value = items.map(item => item.dataset.id).join(',');
		const disabled = items.filter(item => item.classList.contains('pmss-off')).map(item => item.dataset.id).join(',');
		const isChanged = input.value !== value || disabledInput.value !== disabled;
		input.value = value;
		disabledInput.value = disabled;
		showCount(field);
		// ProcessWire listens to this event to warn about changes that are not saved.
		if(isChanged) $(input).trigger('change');
	}

	/** Show the number of entries, or the hint for an empty list */
	function showCount(field) {
		const count = field.querySelectorAll('.pmss-items > .pmss-item').length;
		field.classList.toggle('pmss-is-empty', !count);
		field.querySelector('.pmss-count').textContent = count > 1 ? textsOf(field).selected.replace('%d', count) : '';
	}

	/** Switch an entry on or off */
	function toggle(item) {
		const texts = textsOf(item.closest('.pmss'));
		const isOff = item.classList.toggle('pmss-off');
		const button = item.querySelector('.pmss-toggle');
		const label = isOff ? texts.enable : texts.disable;
		button.title = label;
		button.setAttribute('aria-label', label);
		button.setAttribute('aria-pressed', isOff ? 'false' : 'true');
		button.querySelector('i').className = 'fa fa-toggle-' + (isOff ? 'off' : 'on');
		item.querySelector('.pmss-badge-off').hidden = !isOff;
	}

	/** Create an entry from the template of the input */
	function createItem(field, page) {
		const item = field.querySelector('template').content.firstElementChild.cloneNode(true);
		item.dataset.id = page.id;
		item.querySelector('.pmss-label').textContent = page.label;
		item.querySelector('.pmss-path').textContent = page.path;
		item.querySelector('.pmss-badge-unpublished').hidden = !page.unpublished;
		item.querySelector('.pmss-badge-hidden').hidden = !page.hidden;
		if(page.edit) {
			const link = item.querySelector('.pmss-edit');
			link.href = page.edit + (page.edit.includes('?') ? '&' : '?') + 'modal=1';
			link.hidden = false;
		}
		return item;
	}

	/** Prepare an input: count the entries and make them sortable */
	function start(field) {
		if(field.dataset.ready) return;
		field.dataset.ready = '1';
		showCount(field);
		if(field.classList.contains('pmss-single') || !$.fn.sortable) return;
		$(field.querySelector('.pmss-items')).sortable({
			axis: 'y',
			handle: '.pmss-handle',
			// Buttons cannot start a drag by default.
			cancel: '',
			distance: 3,
			tolerance: 'pointer',
			placeholder: 'pmss-placeholder',
			forcePlaceholderSize: true,
			// Inputs can be inside of repeaters, which are sortable as well.
			start: event => event.stopPropagation(),
			update: event => {
				event.stopPropagation();
				store(field);
			}
		});
	}

	/** Prepare all inputs below an element */
	function startAll(root) {
		(root || document).querySelectorAll('.pmss').forEach(start);
	}

	/*** DIALOG ************************************************************************************************/

	/**
	 * Open the dialog for an input
	 */
	function openDialog(field) {
		if(dialog) return;
		const texts = textsOf(field);
		const maximum = parseInt(field.dataset.maximum, 10) || 0;
		const isSingle = maximum === 1;
		// Map of the selected pages. It keeps the order in which they were added. The value is null for known entries.
		const selected = new Map(Array.from(field.querySelectorAll('.pmss-items > .pmss-item')).map(item => [item.dataset.id, null]));
		let searchTimer = 0, searchNumber = 0;

		// Build the dialog. The label of the field tells for what the pages are selected.
		const heading = field.closest('.Inputfield');
		const label = heading ? heading.querySelector('.InputfieldHeader') : null;
		dialog = create('dialog', 'pmss-dialog', null, { 'aria-label': texts.title });
		const header = create('header', 'pmss-dialog-header');
		const title = create('div', 'pmss-dialog-title');
		title.append(create('strong', '', texts.title));
		if(label) title.append(create('span', '', label.textContent.trim()));
		const closeButton = createButton('pmss-button', '', 'times', texts.close);
		header.append(title, closeButton);
		const searchBox = create('div', 'pmss-search');
		const search = create('input', 'uk-input', null, { type: 'text', placeholder: texts.search, 'aria-label': texts.search, autocomplete: 'off', spellcheck: 'false' });
		const clearButton = createButton('pmss-button', '', 'times-circle', texts.clear);
		clearButton.hidden = true;
		searchBox.append(icon('search'), search, clearButton);
		const body = create('div', 'pmss-dialog-body');
		const tree = create('div', 'pmss-tree');
		const results = create('div', 'pmss-results');
		results.hidden = true;
		if(isSingle) [tree, results].forEach(element => element.setAttribute('role', 'radiogroup'));
		body.append(tree, results);
		const footer = create('footer', 'pmss-dialog-footer');
		const status = create('span', 'pmss-status', '', { 'aria-live': 'polite' });
		const cancelButton = createButton('ui-button ui-state-default ui-priority-secondary', texts.cancel);
		const applyButton = createButton('ui-button ui-state-default', texts.apply);
		footer.append(status, cancelButton);
		// A single page is taken over with the click on it.
		if(!isSingle) footer.append(applyButton);
		dialog.append(header, searchBox, body, footer);
		document.body.append(dialog);

		/** Ask the server for pages */
		async function request(action, values) {
			const data = new FormData();
			data.append('pageModalSearchAndSelect', action);
			data.append('settings', field.dataset.settings);
			Object.entries(values).forEach(([name, value]) => data.append(name, value));
			const response = await fetch(field.dataset.url, { method: 'POST', body: data, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
			const answer = await response.json();
			if(answer.error) throw new Error(answer.error);
			return answer;
		}

		/** Show how many pages are selected, or a hint */
		function showStatus(message) {
			status.textContent = message || (isSingle ? '' : texts.selected.replace('%d', selected.size));
			status.classList.toggle('pmss-status-hint', !!message);
		}

		/** Update the check marks of all rows. A page can be visible in the tree and in the results. */
		function showSelection() {
			dialog.querySelectorAll('.pmss-row-main[role]').forEach(button => {
				const isSelected = selected.has(button.dataset.id);
				button.setAttribute('aria-checked', isSelected ? 'true' : 'false');
				const kind = isSingle ? 'circle' : 'square';
				button.querySelector('.pmss-check').className = 'pmss-check fa fa-fw fa-' + (isSelected ? 'check-' + kind : kind + '-o');
			});
			showStatus();
		}

		/** Select or deselect a page */
		function select(page) {
			const id = String(page.id);
			if(isSingle) {
				selected.clear();
				selected.set(id, page);
				apply();
				return;
			}
			if(selected.has(id)) selected.delete(id);
			else if(maximum && selected.size >= maximum) return showStatus(texts.maximum.replace('%d', maximum));
			else selected.set(id, page);
			showSelection();
		}

		/** Create the row of a page */
		function createRow(page, isTree) {
			const entry = create('li', 'pmss-node');
			const row = create('div', 'pmss-row' + (page.selectable ? '' : ' pmss-row-locked'));
			entry.append(row);
			let opener = null;
			if(isTree) {
				if(page.children) {
					opener = createButton('pmss-button pmss-opener', '', 'angle-right', texts.open);
					opener.setAttribute('aria-expanded', 'false');
					opener.addEventListener('click', () => toggleNode(entry, page));
					row.append(opener);
				} else row.append(create('span', 'pmss-opener'));
			}
			const main = create('button', 'pmss-row-main', null, { type: 'button' });
			const text = create('span', 'pmss-text');
			text.append(create('span', 'pmss-label', page.label));
			if(!isTree && page.path) text.append(create('span', 'pmss-path', page.path));
			if(page.selectable) {
				main.dataset.id = page.id;
				main.setAttribute('role', isSingle ? 'radio' : 'checkbox');
				main.append(create('i', 'pmss-check', null, { 'aria-hidden': 'true' }));
				main.addEventListener('click', () => select(page));
			} else {
				// Locked pages stay useful: a click opens their children.
				main.title = texts.notSelectable;
				if(opener) main.addEventListener('click', () => toggleNode(entry, page));
				else main.disabled = true;
			}
			main.append(text);
			row.append(main);
			if(page.unpublished) row.append(create('span', 'pmss-badge', texts.unpublished));
			if(page.hidden) row.append(create('span', 'pmss-badge', texts.hidden));
			row.append(create('span', 'pmss-template', page.template));
			return entry;
		}

		/** Show a hint with a button to repeat a failed request */
		function showFailure(container, error, repeat) {
			const box = create('div', 'pmss-hint pmss-hint-error', error instanceof TypeError || error instanceof SyntaxError ? texts.failed : error.message);
			const button = createButton('pmss-link', texts.retry);
			button.addEventListener('click', () => {
				box.remove();
				repeat();
			});
			box.append(' ', button);
			container.append(box);
		}

		/** Load the children of a page and append them */
		async function loadChildren(container, parent, start) {
			const loading = create('div', 'pmss-hint', texts.loading);
			container.append(loading);
			try {
				const answer = await request('tree', { parent: parent, start: start });
				loading.remove();
				let list = container;
				if(answer.root) {
					// The first request also returns the page at which the tree starts.
					const node = createRow(answer.root, true);
					const rootList = create('ul', 'pmss-nodes');
					rootList.append(node);
					container.append(rootList);
					list = create('div', 'pmss-children');
					node.append(list);
					node.classList.add('pmss-open-node');
					const opener = node.querySelector('button.pmss-opener');
					if(opener) opener.setAttribute('aria-expanded', 'true');
					parent = answer.root.id;
				}
				const nodes = create('ul', 'pmss-nodes');
				answer.items.forEach(page => nodes.append(createRow(page, true)));
				list.append(nodes);
				if(!answer.items.length && !answer.next && !start) list.append(create('div', 'pmss-hint', texts.noChildren));
				appendMore(list, answer.next, next => loadChildren(list, parent, next));
				showSelection();
				// A single locked page is only a step on the way, so open it at once.
				if(!start && answer.items.length === 1 && !answer.items[0].selectable && answer.items[0].children) toggleNode(nodes.firstChild, answer.items[0]);
			} catch(error) {
				loading.remove();
				showFailure(container, error, () => loadChildren(container, parent, start));
			}
		}

		/** Append the button for the next block */
		function appendMore(container, next, load) {
			if(!next) return;
			const button = createButton('pmss-link pmss-more', texts.more, 'angle-down');
			button.addEventListener('click', () => {
				button.remove();
				load(next);
			});
			container.append(button);
		}

		/** Open or close a page in the tree. The children are only loaded once. */
		function toggleNode(entry, page) {
			const isOpen = entry.classList.toggle('pmss-open-node');
			entry.querySelector('.pmss-opener').setAttribute('aria-expanded', isOpen ? 'true' : 'false');
			if(!isOpen || entry.querySelector(':scope > .pmss-children')) return;
			const container = create('div', 'pmss-children');
			entry.append(container);
			loadChildren(container, page.id, 0);
		}

		/** Search for the entered words. An empty search field shows the tree again. */
		async function runSearch(start, list) {
			const query = search.value.trim();
			// Answers of older searches are ignored, they can arrive later than newer ones.
			const number = start ? searchNumber : ++searchNumber;
			clearButton.hidden = !query;
			tree.hidden = !!query;
			results.hidden = !query;
			if(!query) return results.replaceChildren();
			const loading = create('div', 'pmss-hint', texts.loading);
			if(!start) results.replaceChildren(loading); else results.append(loading);
			try {
				const answer = await request('search', { query: query, start: start });
				if(number !== searchNumber || !dialog) return;
				loading.remove();
				if(!start) {
					if(!answer.items.length) return results.append(create('div', 'pmss-hint', texts.noResults));
					const bar = create('div', 'pmss-results-bar');
					bar.append(create('span', '', texts.results.replace('%d', answer.total)));
					if(!isSingle) {
						const all = createButton('pmss-link', texts.selectAll);
						all.addEventListener('click', () => selectAll(list));
						bar.append(all);
					}
					list = create('ul', 'pmss-nodes');
					list.pages = [];
					results.append(bar, list);
				}
				answer.items.forEach(page => {
					list.pages.push(page);
					list.append(createRow(page, false));
				});
				appendMore(results, answer.next, next => runSearch(next, list));
				showSelection();
			} catch(error) {
				if(number !== searchNumber) return;
				loading.remove();
				showFailure(results, error, () => runSearch(start, list));
			}
		}

		/** Select all pages of the results that are shown */
		function selectAll(list) {
			const missing = list.pages.filter(page => !selected.has(String(page.id)));
			const free = maximum ? Math.max(0, maximum - selected.size) : missing.length;
			missing.slice(0, free).forEach(page => selected.set(String(page.id), page));
			showSelection();
			if(missing.length > free) showStatus(texts.maximum.replace('%d', maximum));
		}

		/** Take over the selection. Existing entries keep their position and stay switched off, new ones follow at the end. */
		function apply() {
			const list = field.querySelector('.pmss-items');
			list.querySelectorAll(':scope > .pmss-item').forEach(item => {
				if(!selected.has(item.dataset.id)) item.remove();
				else selected.delete(item.dataset.id);
			});
			selected.forEach(page => { if(page) list.append(createItem(field, page)); });
			store(field);
			dialog.close();
		}

		closeButton.addEventListener('click', () => dialog.close());
		cancelButton.addEventListener('click', () => dialog.close());
		applyButton.addEventListener('click', apply);
		clearButton.addEventListener('click', () => {
			search.value = '';
			runSearch(0);
			search.focus();
		});
		search.addEventListener('input', () => {
			clearTimeout(searchTimer);
			searchTimer = setTimeout(() => runSearch(0), 250);
		});
		search.addEventListener('keydown', event => {
			// The first press on Escape clears the search, the next one closes the dialog.
			if(event.key === 'Escape' && search.value) {
				event.preventDefault();
				clearButton.click();
			}
		});
		// A click next to the dialog closes it. Pressing the mouse has to start there as well.
		let isPressedOutside = false;
		dialog.addEventListener('mousedown', event => { isPressedOutside = event.target === dialog; });
		dialog.addEventListener('click', event => { if(isPressedOutside && event.target === dialog) dialog.close(); });
		dialog.addEventListener('close', () => {
			clearTimeout(searchTimer);
			dialog.remove();
			dialog = null;
			document.documentElement.classList.remove('pmss-no-scroll');
			field.querySelector('.pmss-open').focus();
		});

		document.documentElement.classList.add('pmss-no-scroll');
		dialog.showModal();
		// On touch screens the keyboard would cover the tree, so it only opens with a tap on the search field.
		if(window.matchMedia('(pointer: fine)').matches) search.focus();
		showStatus();
		loadChildren(tree, 0, 0);
	}

	/*** EVENTS ************************************************************************************************/

	// Listening on the document also covers inputs that ProcessWire loads later, for example in repeaters.
	document.addEventListener('click', event => {
		const button = event.target.closest('.pmss button');
		if(!button) return;
		const field = button.closest('.pmss');
		const item = button.closest('.pmss-item');
		if(button.classList.contains('pmss-open')) openDialog(field);
		else if(button.classList.contains('pmss-toggle')) toggle(item);
		else if(button.classList.contains('pmss-remove')) {
			// Keep the focus near the removed entry, otherwise keyboard users start at the top of the page.
			const neighbor = item.nextElementSibling || item.previousElementSibling;
			item.remove();
			(neighbor ? neighbor.querySelector('.pmss-remove') : field.querySelector('.pmss-open')).focus();
		} else return;
		if(item) store(field);
	});

	// The arrow keys move an entry while its handle has the focus.
	document.addEventListener('keydown', event => {
		if(event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return;
		const handle = event.target.closest ? event.target.closest('.pmss-handle') : null;
		if(!handle) return;
		event.preventDefault();
		const item = handle.closest('.pmss-item');
		const other = event.key === 'ArrowUp' ? item.previousElementSibling : item.nextElementSibling;
		if(!other) return;
		if(event.key === 'ArrowUp') other.before(item); else other.after(item);
		handle.focus();
		store(item.closest('.pmss'));
	});

	$(function() {
		startAll();
		// ProcessWire triggers these events after it has loaded inputs or opened tabs and repeater items.
		$(document).on('reloaded opened repeateradd', '.Inputfield', function() { startAll(this); });
		$(document).ajaxComplete(() => setTimeout(() => startAll(), 50));
	});
})(jQuery);
