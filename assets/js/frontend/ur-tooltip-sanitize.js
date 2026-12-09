/**
 * Shared tooltip HTML sanitizer for admin and frontend Tooltipster callers.
 *
 * Kept in its own file so ur-my-account can load it in admin without pulling in
 * the full frontend user-registration bundle.
 *
 * @since 5.3.4
 */

/**
 * Tags and attributes a tooltip may keep; anything else is reduced to its text.
 */
var UR_TOOLTIP_ALLOWED_HTML = {
	a: ["href", "title", "target", "rel"],
	b: [],
	blockquote: [],
	br: [],
	button: ["type", "class"],
	code: [],
	div: ["class"],
	em: [],
	h1: [],
	h2: [],
	h3: [],
	h4: [],
	h5: [],
	h6: [],
	hr: [],
	i: [],
	img: ["src", "alt", "width", "height"],
	label: [],
	li: [],
	ol: [],
	p: [],
	pre: [],
	small: [],
	span: ["class"],
	strong: [],
	sub: [],
	sup: [],
	table: [],
	tbody: [],
	td: ["colspan", "rowspan"],
	tfoot: [],
	th: ["colspan", "rowspan"],
	thead: [],
	tr: [],
	u: [],
	ul: []
};

var UR_TOOLTIP_DROPPED_TAGS = ["script", "style", "iframe", "object", "embed", "template"];

var UR_TOOLTIP_SAFE_PROTOCOLS = ["http:", "https:", "mailto:", "tel:"];

/**
 * Check that a link target uses a protocol a tooltip may link to.
 *
 * @param {String} href Link or image target.
 * @param {Array} [protocols] Allowed protocols, defaults to the link protocols.
 * @return {Boolean}
 */
function ur_is_safe_tooltip_href(href, protocols) {
	try {
		return (
			-1 !==
			(protocols || UR_TOOLTIP_SAFE_PROTOCOLS).indexOf(
				new URL(href, window.location.href).protocol
			)
		);
	} catch (e) {
		return false;
	}
}

/**
 * Reduce tooltip markup to the allowlisted tags and attributes.
 *
 * The markup is parsed into an inert document, so nothing in it runs or loads while it is cleaned.
 *
 * @param {String} html Tooltip markup.
 * @return {String} Markup that is safe to render as HTML.
 */
function ur_sanitize_tooltip_html(html) {
	var doc = new DOMParser().parseFromString(String(html), "text/html");

	(function clean(parent) {
		Array.prototype.slice.call(parent.childNodes).forEach(function (node) {
			if (node.nodeType !== 1) {
				return;
			}

			var tag = node.tagName.toLowerCase();

			if (UR_TOOLTIP_DROPPED_TAGS.indexOf(tag) !== -1) {
				parent.removeChild(node);
				return;
			}

			clean(node);

			if (!Object.prototype.hasOwnProperty.call(UR_TOOLTIP_ALLOWED_HTML, tag)) {
				parent.replaceChild(
					doc.createTextNode(node.textContent),
					node
				);
				return;
			}

			Array.prototype.slice.call(node.attributes).forEach(function (attr) {
				var name = attr.name.toLowerCase();

				if (
					UR_TOOLTIP_ALLOWED_HTML[tag].indexOf(name) === -1 ||
					("href" === name && !ur_is_safe_tooltip_href(attr.value)) ||
					("src" === name && !ur_is_safe_tooltip_href(attr.value, ["http:", "https:"]))
				) {
					node.removeAttribute(attr.name);
				}
			});

			// Keep the author's rel values and add the ones a new tab needs.
			if ("a" === tag && node.hasAttribute("target")) {
				var rel = (node.getAttribute("rel") || "").split(/\s+/).filter(Boolean);

				["noopener", "noreferrer"].forEach(function (token) {
					if (rel.indexOf(token) === -1) {
						rel.push(token);
					}
				});
				node.setAttribute("rel", rel.join(" "));
			}
		});
	})(doc.body);

	return doc.body.innerHTML;
}
