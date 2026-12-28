/* Figurenwechsel ohne eigenen Knopf. Ohne JavaScript bleibt der Knopf sichtbar. */
(() => {
	"use strict";

	document.querySelectorAll(".mulinkFigureSwitch").forEach((form) => {
		form.classList.add("mulinkFigureSwitch--auto");
		form.querySelector("select").addEventListener("change", () => form.requestSubmit());
	});
})();
