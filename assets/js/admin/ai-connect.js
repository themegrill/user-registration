/**
 * Connect MCP on Settings, Advanced, AI Integration.
 *
 * Runs the readiness check, makes the AI user and its password in one click once the admin agrees, and shows
 * what the chosen AI app needs.
 */
(function ($) {
	"use strict";

	var cfg = window.urAiConnect || {};
	var i18n = cfg.i18n || {};
	var apps = cfg.apps || {};
	var current = "claude";
	var generated = null;

	function post(action, data) {
		return $.post(cfg.ajaxUrl, $.extend({ action: action, security: cfg.nonce }, data || {}));
	}

	function message(response) {
		return response && response.data && response.data.message ? response.data.message : i18n.failed;
	}

	function notice(text) {
		$("#ur-ai-result").text(text).prop("hidden", !text);
	}

	function copyText(text, button) {
		var done = function () {
			var $button = $(button);

			// An icon button shows a check mark for a moment, then the copy symbol again.
			if ($button.hasClass("ur-ai-iconbtn")) {
				$button.addClass("is-copied").attr({ title: i18n.copied, "aria-label": i18n.copied });
				setTimeout(function () {
					$button.removeClass("is-copied").attr({ title: i18n.copy, "aria-label": i18n.copy });
				}, 1500);
				return;
			}

			var label = $(button).data("label") || $(button).text();
			$(button).data("label", label).text(i18n.copied);
			setTimeout(function () {
				$(button).text(label);
			}, 1500);
		};

		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, function () {
				fallbackCopy(text);
				done();
			});
			return;
		}

		fallbackCopy(text);
		done();
	}

	function fallbackCopy(text) {
		var area = $("<textarea>").val(text).css({ position: "fixed", opacity: 0 }).appendTo("body");
		area[0].select();
		try {
			document.execCommand("copy");
		} catch (e) {
			// The text stays on screen to copy by hand.
		}
		area.remove();
	}

	// One box per thing to paste. Before generating there is a single empty box with the waiting text; after,
	// each snippet of the app gets its own box and its own Copy button (Claude has two: Code and Desktop).
	function drawPrompts(app, data) {
		var holder = $("#ur-ai-prompts").empty();

		if (!data) {
			holder.append($('<div class="ur-ai-prompt">').append($("<pre>").attr("data-empty", holder.data("empty"))));
			return;
		}

		app.snippets.forEach(function (item) {
			var box = $('<div class="ur-ai-prompt">');

			if (item.label) {
				box.addClass("ur-ai-prompt--titled").append($('<p class="ur-ai-prompt__label">').text(item.label).append(item.tag ? $('<span class="ur-ai-prompt__tag">').text(item.tag) : ""));
			}

			if (item.hint) {
				box.append($('<p class="ur-ai-prompt__hint">').text(item.hint));
			}

			// The one-click link sits above the box so it is the first thing to see.
			if (item.link && data.snippets[item.link]) {
				box.append($('<a class="ur-ai-cursor-add">').attr("href", data.snippets[item.link]).text(i18n.addToCursor));
			}

			box.append(
				$('<div class="ur-ai-prompt__code">').append(
					$("<pre>").text(data.snippets[item.key]),
					$('<button type="button" class="ur-ai-iconbtn ur-ai-copy-prompt">').attr({ title: i18n.copy, "aria-label": i18n.copy }).html(cfg.copyIcon),
					$('<button type="button" class="ur-ai-iconbtn ur-ai-download-prompt">').attr({ title: i18n.download, "aria-label": i18n.download, "data-name": "ur-ai-" + item.key }).html(cfg.downloadIcon)
				)
			);
			holder.append(box);
		});
	}

	// A fresh page starts from nothing: nothing generated, nothing agreed to. Each generate makes a password named after the app it was made for, so the activity log can tell the apps apart.
	function selectApp(key) {
		var app = apps[key];

		if (!app) {
			return;
		}

		current = key;
		$(".ur-ai-apps__tab[data-app]").each(function () {
			$(this).toggleClass("is-active", $(this).data("app") === key);
		});
		$("#ur-ai-panel-title").text(i18n.title.replace("%s", app.label));
		$("#ur-ai-panel-intro").text(app.intro);
		$("#ur-ai-consent").prop("checked", false);
		$("#ur-ai-create").prop("disabled", true);
		notice("");

		// A prompt that was generated stays while the person looks at the other apps, which all share the same
		// password. It is only forgotten on reload, or when the passwords are removed.
		if (generated) {
			showResult(generated);
			return;
		}

		drawPrompts(app, null);
		$("#ur-ai-copy-pass, #ur-ai-once").prop("hidden", true);
		$("#ur-ai-m-user, #ur-ai-m-pass").text("-");
	}

	// Redraw what the server says exists: the checks, the connected apps and, once the AI user exists, the
	// agreement that no longer talks about making a user.
	// The status sits with the tabs. Clicking it opens the checks. When something failed, that list is already open
	// on load, and the close button puts it away. It stays off the Connect panel.
	function updateSummary() {
		var bad = $("#ur-ai-checks").children(".is-bad").length;
		var warn = $("#ur-ai-checks").children(".is-warn").length;
		var text = warn ? i18n.readyWarn : i18n.ready;

		if (bad) {
			text = 1 === bad ? i18n.attention1 : i18n.attentionN.replace("%d", bad);
		}

		$("#ur-ai-ready-status").removeClass("is-ok is-warn is-bad is-loading").addClass(bad ? "is-bad" : warn ? "is-warn" : "is-ok").text(text);
	}

	function setPop(open) {
		$("#ur-ai-ready-pop").prop("hidden", !open);
		$("#ur-ai-ready-status").attr("aria-expanded", open ? "true" : "false");
	}

	function applyState(data) {
		if (data.checks) {
			$("#ur-ai-checks").html(data.checks);
			updateSummary();
		}

		if (undefined !== data.last) {
			$("#ur-ai-last").text(data.last).toggleClass("is-warn", !!data.admin);
		}

		if (undefined !== data.connections) {
			$("#ur-ai-connections").html(data.connections);
			$(document).trigger("ur-ai-connections-changed");
		}

		if (data.consent) {
			var text = $("#ur-ai-consent-text");
			var manual = $("#ur-ai-manual").prop("hidden") === false;

			text.data("base", data.consent.prompt).data("alt", data.consent.password).html(manual ? data.consent.password : data.consent.prompt);
		}
	}

	function showResult(data) {
		generated = data;
		drawPrompts(apps[current], data);
		$("#ur-ai-copy-pass, #ur-ai-once").prop("hidden", false);
		$("#ur-ai-m-user").text(data.login);
		$("#ur-ai-m-pass").text(data.password);
		$("#ur-ai-m-endpoint").text(data.endpoint);
		$("#ur-ai-copy-pass").data("password", data.password.replace(/\s+/g, ""));
	}

	selectApp(current);

	// A failed check is the reason to look, so the list is open when the page loads. A warning stays closed.
	if ($("#ur-ai-checks").children(".is-bad").length) {
		setPop(true);
	}

	var tutorialSrc = "https://www.youtube.com/embed/CONolTgnlT0?autoplay=1&rel=0";

	function tutorialPop() {
		var pop = $("#ur-ai-video-pop");

		if (pop.length) {
			return pop;
		}

		pop = $(
			'<div class="ur-ai-video-pop" id="ur-ai-video-pop" role="dialog" aria-modal="true" aria-label="' +
				$("<div>").text(i18n.tutorial || "").html() +
				'" hidden>' +
				'<div class="ur-ai-video-pop__frame">' +
				'<button type="button" class="ur-ai-video-pop__close" aria-label="' +
				$("<div>").text(i18n.close || "Close").html() +
				'">&times;</button>' +
				'<iframe title="' +
				$("<div>").text(i18n.tutorial || "").html() +
				'" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe>' +
				"</div>" +
				"</div>"
		);
		$("body").append(pop);

		return pop;
	}

	// The control that opened the tutorial, so focus goes back to it when the tutorial closes.
	var tutorialOpener = null;

	function openTutorial() {
		var pop = tutorialPop();

		tutorialOpener = document.activeElement;
		pop.find("iframe").attr("src", tutorialSrc);
		pop.prop("hidden", false);
		pop.find(".ur-ai-video-pop__close").trigger("focus");
	}

	function closeTutorial() {
		var pop = $("#ur-ai-video-pop");

		if (!pop.length || pop.prop("hidden")) {
			return;
		}

		pop.prop("hidden", true);
		pop.find("iframe").attr("src", "");

		if (tutorialOpener && document.body.contains(tutorialOpener)) {
			$(tutorialOpener).trigger("focus");
		}

		tutorialOpener = null;
	}

	$(document).on("click", ".ur-ai-watch", function (event) {
		event.preventDefault();
		openTutorial();
	});

	$(document).on("click", ".ur-ai-video-pop__close", closeTutorial);

	// Keep Tab inside the open tutorial: from the close button to the video and back.
	$(document).on("keydown", "#ur-ai-video-pop", function (event) {
		if ("Tab" !== event.key) {
			return;
		}

		var close = $(this).find(".ur-ai-video-pop__close")[0];
		var frame = $(this).find("iframe")[0];
		var first = event.shiftKey ? close : frame;

		if (document.activeElement === first || !$.contains(this, document.activeElement)) {
			event.preventDefault();
			(event.shiftKey ? frame : close).focus();
		}
	});

	$(document).on("click", "#ur-ai-video-pop", function (event) {
		if (event.target === this) {
			closeTutorial();
		}
	});

	$(document).on("keydown", function (event) {
		if ("Escape" !== event.key) {
			return;
		}

		var video = $("#ur-ai-video-pop");

		if (video.length && !video.prop("hidden")) {
			closeTutorial();
			return;
		}

		if (!$("#ur-ai-ready-pop").prop("hidden")) {
			setPop(false);
		}
	});

	$(document).on("click", ".ur-ai-apps__tab[data-app]", function () {
		selectApp($(this).data("app"));
	});

	$(document).on("change", "#ur-ai-consent", function () {
		$("#ur-ai-create").prop("disabled", !this.checked);
	});

	$(document).on("click", "#ur-ai-manual-toggle", function () {
		var button = $(this);
		var manual = $("#ur-ai-manual").prop("hidden");

		// Two views of one panel: the prompt to paste, or the details to type in by hand.
		$("#ur-ai-manual").prop("hidden", !manual);
		$("#ur-ai-prompts").prop("hidden", manual);
		button.data("label", button.data("label") || button.text());
		button.text(manual ? button.data("alt") : button.data("label"));

		// The button and the agreement say what they will do in this view.
		[$("#ur-ai-create"), $("#ur-ai-consent-text")].forEach(function (item, index) {
			var html = index ? "html" : "text";

			if (!item.data("base")) {
				item.data("base", item[html]());
			}

			item[html](manual ? item.data("alt") : item.data("base"));
		});
	});

	$(document).on("click", ".ur-ai-copy-prompt", function () {
		copyText($(this).siblings("pre").text(), this);
	});

	// The same text as Copy, kept as a plain text file for later.
	$(document).on("click", ".ur-ai-download-prompt", function () {
		var url = URL.createObjectURL(new Blob([$(this).siblings("pre").text()], { type: "text/plain" }));
		var link = $("<a>").attr({ href: url, download: $(this).data("name") + ".txt" }).appendTo("body");

		link[0].click();
		link.remove();
		URL.revokeObjectURL(url);
	});

	$(document).on("click", "#ur-ai-copy-pass", function () {
		copyText($(this).data("password"), this);
	});

	// A quiet suggestion at the bottom: one question at a time, from all of them, starting with one that only looks.
	// The shuffle button picks another at random, never the same one twice in a row.
	var asks = [];

	Object.keys(cfg.asks || {}).forEach(function (level) {
		(cfg.asks[level].questions || []).forEach(function (text) {
			asks.push(text);
		});
	});

	var askIndex = 0;

	function showAsk() {
		if (!asks[askIndex]) {
			return;
		}

		$("#ur-ai-ask-text").text(asks[askIndex]);
		$("#ur-ai-ask-next").prop("hidden", asks.length < 2);
	}

	$(document).on("click", "#ur-ai-ask-next", function () {
		var next = askIndex;

		while (asks.length > 1 && next === askIndex) {
			next = Math.floor(Math.random() * asks.length);
		}

		askIndex = next;
		showAsk();
	});

	$(document).on("click", "#ur-ai-ask-copy", function () {
		copyText($("#ur-ai-ask-text").text(), this);
	});

	// Every row spins while the site is checked, then settles one after another into a tick or a cross.
	// The spinner shows for a moment even when the answer is instant, so the check is seen to happen.
	$(document).on("click", "#ur-ai-ready-status", function () {
		setPop($("#ur-ai-ready-pop").prop("hidden"));
	});

	$(document).on("click", "#ur-ai-ready-close", function () {
		setPop(false);
	});

	// Clicking anywhere else, or pressing Escape, closes the popover.
	$(document).on("click", function (event) {
		if (!$(event.target).closest("#ur-ai-ready").length) {
			setPop(false);
		}
	});

	$(document).on("click", "#ur-ai-check", function () {
		var button = $(this).prop("disabled", true);
		var list = $("#ur-ai-checks");
		var started = Date.now();

		// Open the popover so every row is seen spinning, and say so in the status.
		setPop(true);
		$("#ur-ai-ready-status").removeClass("is-ok is-warn is-bad").addClass("is-loading").text(i18n.checking);
		list.children().removeClass("is-ok is-warn is-bad").addClass("is-loading");

		function settle(data) {
			var rows = $("<ul>").html(data.checks).children();

			rows.each(function (index) {
				var row = this;

				setTimeout(function () {
					list.children().eq(index).replaceWith(row);
				}, index * 220);
			});

			setTimeout(function () {
				// Rows may have been added or removed since the last check, so end on exactly what the server sent.
				list.html(data.checks);
				updateSummary();

				if (undefined !== data.last) {
					$("#ur-ai-last").text(data.last).toggleClass("is-warn", !!data.admin);
				}

				button.prop("disabled", false);
			}, rows.length * 220 + 50);
		}

		post("ur_ai_connect_check")
			.done(function (response) {
				if (!response.success) {
					list.children().removeClass("is-loading");
					updateSummary();
					button.prop("disabled", false);
					return;
				}

				setTimeout(function () {
					settle(response.data);
				}, Math.max(0, 600 - (Date.now() - started)));
			})
			.fail(function () {
				list.children().removeClass("is-loading");
				updateSummary();
				button.prop("disabled", false);
			});
	});

	$(document).on("click", "#ur-ai-create", function () {
		var button = $(this).prop("disabled", true);

		button.addClass("ur-ai-busy");
		notice("");

		post("ur_ai_connect_create", { app: apps[current].name || apps[current].label })
			.done(function (response) {
				if (response.success) {
					showResult(response.data);
					applyState(response.data);
				} else {
					notice(message(response));
				}
			})
			.fail(function (xhr) {
				notice(message(xhr.responseJSON));
			})
			.always(function () {
				// The consent covers one password. Ask again for the next one.
				button.removeClass("ur-ai-busy").prop("disabled", true);
				$("#ur-ai-consent").prop("checked", false);
			});
	});

	$(document).on("click", "#ur-ai-revoke", function () {
		if (!window.confirm(i18n.confirm)) {
			return;
		}

		var link = $(this);

		link.addClass("ur-ai-busy").prop("disabled", true);
		post("ur_ai_connect_revoke")
			.done(function (response) {
				if (response.success) {
					applyState(response.data);
					generated = null;
					selectApp(current);
					notice(i18n.removed);
				}
			})
			.fail(function (xhr) {
				notice(message(xhr.responseJSON));
			})
			.always(function () {
				link.removeClass("ur-ai-busy").prop("disabled", false);
			});
	});

	// Install and activate, or only activate, the MCP Adapter plugin, after asking.
	$(document).on("click", '.ur-ai-fix[data-do="install"], .ur-ai-fix[data-do="activate"]', function () {
		var button = $(this);

		if (!window.confirm("activate" === button.data("do") ? i18n.confirmActivate : i18n.confirmInstall)) {
			return;
		}

		var row = button.closest("li");

		button.addClass("ur-ai-busy").prop("disabled", true);
		row.find("em").text("");
		post("ur_ai_connect_adapter")
			.done(function (response) {
				if (!response.success) {
					row.find("em").text(message(response));
					return;
				}

				// A plugin that was just switched on answers from the next request, so check again.
				post("ur_ai_connect_check").done(function (checked) {
					if (checked.success) {
						applyState(checked.data);
					}
				});
			})
			.fail(function (xhr) {
				row.find("em").text(message(xhr.responseJSON));
			})
			.always(function () {
				button.removeClass("ur-ai-busy").prop("disabled", false);
			});
	});

	// Turn on Enable Log from the warning row, after asking, so the AI actions are recorded.
	$(document).on("click", '.ur-ai-fix[data-do="log"]', function () {
		var button = $(this);

		if (!window.confirm(i18n.confirmLog)) {
			return;
		}

		var row = button.closest("li");

		button.addClass("ur-ai-busy").prop("disabled", true);
		post("ur_ai_connect_log")
			.done(function (response) {
				if (response.success) {
					applyState(response.data);
				}
			})
			.fail(function (xhr) {
				row.find("em").text(message(xhr.responseJSON));
			})
			.always(function () {
				button.removeClass("ur-ai-busy").prop("disabled", false);
			});
	});

	// The user check has no password to show, so its button opens the Connect MCP tab and points at the next step: the
	// Generate button, or the box to tick first while that button is still off.
	$(document).on("click", '.ur-ai-fix[data-do="connect"]', function () {
		setPop(false);
		$(document).trigger("ur-ai-show-connect");

		var target = $("#ur-ai-create").prop("disabled") ? $("#ur-ai-consent") : $("#ur-ai-create");

		if (target.length) {
			target[0].scrollIntoView({ block: "center" });
			target.trigger("focus");
		}
	});

	$(document).on("click", ".ur-ai-remove-one", function () {
		if (!window.confirm(i18n.confirmOne)) {
			return;
		}

		var link = $(this);
		var row = link.closest("li").addClass("is-removing");

		link.addClass("ur-ai-busy").prop("disabled", true);
		post("ur_ai_connect_remove", { uuid: link.data("uuid") })
			.done(function (response) {
				if (response.success) {
					applyState(response.data);
					selectApp(current);
					notice(i18n.removed);
				}
			})
			.fail(function (xhr) {
				notice(message(xhr.responseJSON));
			})
			.always(function () {
				row.removeClass("is-removing");
				link.removeClass("ur-ai-busy").prop("disabled", false);
			});
	});
})(jQuery);
