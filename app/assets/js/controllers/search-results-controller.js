import { Controller } from "@hotwired/stimulus";
import { createControllerScope } from "../services/controller-scope-service.js";

/** How long to keep the section in place while the page finishes laying out. */
const SETTLE_MS = 2000;

/**
 * Search Results Stimulus Controller
 *
 * Keeps the section a "More" link jumped to (`#search-results-<key>`) at the top of the view.
 * The browser jumps there as the page opens, but notices shown after load, such as the
 * trusted-device card, can push the section down. Until the layout settles, or the member
 * scrolls, clicks, or presses a key, the section is scrolled back into place whenever the page
 * changes size.
 */
class SearchResultsController extends Controller {
    connect() {
        this.lifecycle = createControllerScope();
        const section = this.linkedSection();
        if (!section || typeof ResizeObserver === "undefined") return;

        this.observer = new ResizeObserver(() => section.scrollIntoView({ block: "start" }));
        this.observer.observe(document.body);
        const stop = () => this.release();
        for (const type of ["wheel", "touchstart", "pointerdown", "keydown"]) {
            this.lifecycle.listen(window, type, stop, { once: true, passive: true });
        }
        this.lifecycle.setTimeout(stop, SETTLE_MS);
    }

    disconnect() {
        this.release();
        this.lifecycle?.dispose();
    }

    /** The results section named by the address, if it is on this page. */
    linkedSection() {
        let id;
        try {
            id = decodeURIComponent(window.location.hash.slice(1));
        } catch {
            return null;
        }
        if (!id.startsWith("search-results-")) return null;
        const section = document.getElementById(id);

        return section && this.element.contains(section) ? section : null;
    }

    release() {
        this.observer?.disconnect();
        this.observer = null;
    }
}

if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["search-results"] = SearchResultsController;
