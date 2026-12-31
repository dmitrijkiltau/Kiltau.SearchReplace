// The Neos backend sets no viewport, so phones would show the module as a shrunken desktop page.
if (!document.querySelector('meta[name="viewport"]')) {
	const viewport = document.createElement("meta");
	viewport.name = "viewport";
	viewport.content = "width=device-width, initial-scale=1";
	document.head.append(viewport);
}

const searchForm = () => document.querySelector(".search-replace-form");
const field = (form, name) => form.querySelector(`[name="moduleArguments[${name}]"]`);
const matches = (within) => [...within.querySelectorAll('.search-replace-match input[type="checkbox"]:enabled')];

// A box that selects several matches shows how many of them are selected. With a single match there is nothing it adds.
const reflect = (box, boxes) => {
	(box.closest("label") ?? box).classList.toggle("search-replace-redundant", boxes.length < 2);
	const count = boxes.filter((match) => match.checked).length;
	box.checked = count > 0 && count === boxes.length;
	box.indeterminate = count > 0 && count < boxes.length;
};

// The number on the button, and the boxes that select all
const update = () => {
	for (const preview of document.querySelectorAll(".search-replace-preview")) {
		const button = preview.querySelector('button[type="submit"]');
		if (!button) {
			continue;
		}
		const boxes = matches(preview);
		const count = boxes.filter((box) => box.checked).length;
		preview.querySelector(".search-replace-selected").textContent = count;
		// never replace with anything but what the preview shows
		const isStale = field(preview, "replacement").value !== field(searchForm(), "replacement").value;
		button.disabled = count === 0 || isStale;
		reflect(preview.querySelector(".search-replace-all"), boxes);
		for (const page of preview.querySelectorAll(".search-replace-page")) {
			reflect(page.querySelector(".search-replace-page-all"), matches(page));
		}
	}
};

// The text fields are as high as their text, the styles limit that to three lines
const fit = () => {
	for (const area of document.querySelectorAll("textarea.search-replace-field")) {
		area.style.height = "auto";
		// a hidden field has no height yet
		if (area.scrollHeight) {
			area.style.height = `${area.scrollHeight + area.offsetHeight - area.clientHeight}px`;
		}
	}
};

// Enter searches, as in a one line field
document.addEventListener("keydown", (event) => {
	if (event.key === "Enter" && !event.isComposing && event.target.matches("textarea.search-replace-field")) {
		event.preventDefault();
		event.target.form.requestSubmit();
	}
});

// Searches again with what the form holds now, once there is something to replace the results of
let timer;
const searchAgain = () => {
	const form = searchForm();
	if (form && field(form, "query").value && document.querySelector("#search-replace-results > *")) {
		form.requestSubmit();
	}
};

document.addEventListener("submit", ({ target }) => {
	if (target.classList.contains("search-replace-form")) {
		clearTimeout(timer);
	}
});

document.addEventListener("input", ({ target }) => {
	if (target.matches("textarea.search-replace-field")) {
		// pasted line breaks would be searched for, and there is nothing to type them with
		if (/[\r\n]/.test(target.value)) {
			target.value = target.value.replace(/[\r\n]+/g, " ");
		}
		fit();
	}
	if (target.id !== "search-replace-replacement") {
		return;
	}
	update();
	clearTimeout(timer);
	if (document.querySelector('.search-replace-preview button[type="submit"]')) {
		timer = setTimeout(searchAgain, 400);
	}
});

document.addEventListener("change", ({ target }) => {
	// the options apply at once
	if (target.closest(".search-replace-form") && target.matches('input[type="checkbox"], input[type="radio"]')) {
		if (target.classList.contains("search-replace-mode") && target.checked) {
			fit();
			document.getElementById("search-replace-replacement").focus();
		}
		searchAgain();
		return;
	}
	const preview = target.closest(".search-replace-preview");
	if (!preview) {
		return;
	}
	const scope = target.classList.contains("search-replace-all")
		? preview
		: target.classList.contains("search-replace-page-all") && target.closest(".search-replace-page");
	if (scope) {
		for (const box of matches(scope)) {
			box.checked = target.checked;
		}
	}
	update();
});

// on narrow screens language and site are only shown on request
document.addEventListener("click", ({ target }) => {
	const toggle = target.closest(".search-replace-facets-toggle");
	const facets = toggle && document.getElementById(toggle.getAttribute("aria-controls"));
	if (!facets) {
		return;
	}
	toggle.setAttribute("aria-expanded", String(facets.classList.toggle("search-replace-facets--open")));
});

// A new preview of the same search, such as for another replacement, keeps what was deselected
let deselected = null;
const searchOf = (preview) =>
	JSON.stringify(["query", "matchCase", "wholeWords"].map((name) => field(preview, name).value));
const replacingPreview = () => document.querySelector(".search-replace-preview[hx-post]");

document.addEventListener("htmx:beforeSwap", (event) => {
	// Once the session has expired, a background request is redirected to the login page, which htmx would paste into the
	// module without its styles. Loading the whole page again shows the login page as it should look.
	if (/\/neos\/login(\?|$)/.test(event.detail.xhr.responseURL)) {
		event.detail.shouldSwap = false;
		window.location.reload();
		return;
	}
	const preview = replacingPreview();
	if (preview) {
		const ids = matches(preview).filter((box) => !box.checked).map((box) => box.value);
		deselected = { search: searchOf(preview), ids: new Set(ids) };
	}
});

document.addEventListener("htmx:afterSettle", () => {
	const preview = replacingPreview();
	if (preview && deselected?.search === searchOf(preview)) {
		for (const box of matches(preview)) {
			box.checked &&= !deselected.ids.has(box.value);
		}
	}
	update();
});

// htmx enables the button again once a request is done
document.addEventListener("htmx:afterRequest", update);
document.addEventListener("DOMContentLoaded", () => {
	update();
	fit();
});
window.addEventListener("resize", fit);
update();
fit();
