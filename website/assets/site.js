/* PocketMine-Fenix website: theme toggle, mobile menu, copy buttons, latest release. No dependencies. */
(function () {
	"use strict";

	var REPO = "PocketMine-Fenix/PocketMine-Fenix";
	var es = document.documentElement.lang === "es";
	var T = es ? {
		light: "Cambiar a tema claro", dark: "Cambiar a tema oscuro",
		copy: "Copiar", copied: "Copiado",
		download: "Descargar", released: "Publicada el", size: "MB",
		menuOpen: "Abrir menú", menuClose: "Cerrar menú"
	} : {
		light: "Switch to light theme", dark: "Switch to dark theme",
		copy: "Copy", copied: "Copied",
		download: "Download", released: "Released", size: "MB",
		menuOpen: "Open menu", menuClose: "Close menu"
	};

	function store(key, value) {
		try {
			if (value === undefined) return localStorage.getItem(key);
			localStorage.setItem(key, value);
		} catch (e) { /* storage unavailable: theme simply won't persist */ }
		return null;
	}

	/* Theme ---------------------------------------------------------- */
	var root = document.documentElement;
	var media = window.matchMedia ? window.matchMedia("(prefers-color-scheme: dark)") : null;
	function currentTheme() {
		return root.getAttribute("data-theme") || (media && media.matches ? "dark" : "light");
	}
	function labelThemeButton() {
		var btn = document.querySelector(".theme-toggle");
		if (btn) {
			var label = currentTheme() === "dark" ? T.light : T.dark;
			btn.setAttribute("aria-label", label);
			btn.setAttribute("title", label);
		}
	}
	var themeBtn = document.querySelector(".theme-toggle");
	if (themeBtn) {
		themeBtn.addEventListener("click", function () {
			var next = currentTheme() === "dark" ? "light" : "dark";
			root.setAttribute("data-theme", next);
			store("fenix-theme", next);
			labelThemeButton();
		});
		if (media && media.addEventListener) media.addEventListener("change", labelThemeButton);
		labelThemeButton();
	}

	/* Mobile menu ---------------------------------------------------- */
	var menuBtn = document.querySelector(".menu-toggle");
	var nav = document.getElementById("site-nav");
	if (menuBtn && nav) {
		var setMenu = function (open) {
			nav.classList.toggle("open", open);
			menuBtn.setAttribute("aria-expanded", open ? "true" : "false");
			menuBtn.setAttribute("aria-label", open ? T.menuClose : T.menuOpen);
		};
		menuBtn.addEventListener("click", function () { setMenu(!nav.classList.contains("open")); });
		nav.addEventListener("click", function (e) { if (e.target.closest("a")) setMenu(false); });
		document.addEventListener("keydown", function (e) {
			if (e.key === "Escape" && nav.classList.contains("open")) { setMenu(false); menuBtn.focus(); }
		});
	}

	/* Copy buttons --------------------------------------------------- */
	document.querySelectorAll("pre.cmd").forEach(function (pre) {
		if (!navigator.clipboard) return;
		var code = pre.querySelector("code");
		var btn = document.createElement("button");
		btn.type = "button";
		btn.className = "copy";
		btn.textContent = T.copy;
		btn.addEventListener("click", function () {
			navigator.clipboard.writeText(code.textContent.trim()).then(function () {
				btn.textContent = T.copied;
				setTimeout(function () { btn.textContent = T.copy; }, 1600);
			});
		});
		pre.appendChild(btn);
	});

	/* Latest release ------------------------------------------------- */
	// The page already links to /releases/latest/download/..., which always works.
	// This only adds the version number, date and size when the GitHub API answers.
	function showRelease(r) {
		if (!r || !r.tag_name) return;
		var version = r.tag_name.replace(/^v/, "");
		var phar = (r.assets || []).filter(function (a) { return /\.phar$/.test(a.name); })[0];
		document.querySelectorAll("[data-release-version]").forEach(function (el) { el.textContent = version; });
		document.querySelectorAll("[data-release-link]").forEach(function (el) { el.href = r.html_url; });
		if (phar) {
			document.querySelectorAll("[data-release-download]").forEach(function (el) { el.href = phar.browser_download_url; });
			document.querySelectorAll("[data-release-size]").forEach(function (el) {
				el.textContent = "· " + (phar.size / 1048576).toFixed(1) + " " + T.size;
			});
		}
		if (r.published_at) {
			var d = new Date(r.published_at);
			var text = d.toLocaleDateString(es ? "es" : "en", { year: "numeric", month: "long", day: "numeric" });
			document.querySelectorAll("[data-release-date]").forEach(function (el) {
				el.textContent = T.released + " " + text;
				el.setAttribute("datetime", r.published_at);
			});
		}
		document.querySelectorAll("[data-release-ready]").forEach(function (el) { el.hidden = false; });
	}

	var CACHE = "fenix-release";
	var cached = null;
	try { cached = JSON.parse(sessionStorage.getItem(CACHE) || "null"); } catch (e) { cached = null; }
	if (cached && Date.now() - cached.t < 3600000) {
		showRelease(cached.r);
	} else if (window.fetch) {
		fetch("https://api.github.com/repos/" + REPO + "/releases/latest", { headers: { Accept: "application/vnd.github+json" } })
			.then(function (res) { return res.ok ? res.json() : null; })
			.then(function (r) {
				if (!r) return;
				var slim = {
					tag_name: r.tag_name, html_url: r.html_url, published_at: r.published_at,
					assets: (r.assets || []).map(function (a) { return { name: a.name, size: a.size, browser_download_url: a.browser_download_url }; })
				};
				try { sessionStorage.setItem(CACHE, JSON.stringify({ t: Date.now(), r: slim })); } catch (e) { /* ignore */ }
				showRelease(slim);
			})
			.catch(function () { /* offline or rate-limited: the static links still work */ });
	}
})();
