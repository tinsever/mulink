/* Das Kürzel folgt dem Namen, bis jemand es selbst ändert. Ohne JavaScript bildet es der Server aus dem Namen. */
(() => {
	"use strict";

	const name = document.querySelector("input[name=name]");
	const handle = document.querySelector("input[name=handle]");
	if (!name || !handle || handle.value !== "") return;

	const common = /^(das|der|die|freie[rs]?|gro(ss|ß)?herzogtum|herzogtum|f(ue|ü)rstentum|k(oe|ö)nigreich|kaiserreich|republik|bundesrepublik|staat|stadtstaat|union|von|und)$/i;
	const suggest = () => {
		const words = name.value.trim().split(/\s+/);
		const rest = words.filter((word) => !common.test(word));
		handle.value = (rest.length ? rest : words).join("-").toLowerCase()
			.replaceAll("ä", "ae").replaceAll("ö", "oe").replaceAll("ü", "ue").replaceAll("ß", "ss")
			.normalize("NFD").replace(/[\u0300-\u036f]/g, "").replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "").slice(0, 40).replace(/-+$/, "");
	};
	suggest();
	name.addEventListener("input", suggest);
	handle.addEventListener("input", () => name.removeEventListener("input", suggest), { once: true });
})();
