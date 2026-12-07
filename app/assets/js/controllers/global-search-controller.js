import { Controller } from "@hotwired/stimulus";
import { createControllerScope } from "../services/controller-scope-service.js";

const OPTION_SELECTOR = "[role='option']:not([aria-disabled='true'])";

/** Answers kept per page so retyping or deleting characters does not search again. */
const CACHE_LIMIT = 20;
const CACHE_TTL_MS = 60000;

/**
 * Global Search Stimulus Controller
 *
 * Turns the header search form into an ARIA combobox. Typing loads suggestions as listbox
 * options rendered by the server; focus stays in the field while the arrow keys move the
 * active option. Enter opens the active option, or submits the form to the full results
 * page when none is active. Ctrl+K or Cmd+K focuses the field from anywhere on the page.
 * Answers are kept in memory for a minute, for this page only, so going back to text already
 * searched shows its suggestions without asking the server again.
 *
 * Targets:
 * - input: the search field (combobox)
 * - panel: the dropdown that holds the listbox and the empty message
 * - listbox: receives the suggested options
 * - empty: visible message when there is nothing to choose
 * - status: polite live region that announces the outcome
 *
 * Values:
 * - url: suggestions endpoint
 * - minLength: fewest characters that start a search
 * - delay: milliseconds to wait after typing stops
 * - errorMessage: text shown when suggestions cannot be loaded
 */
class GlobalSearchController extends Controller {
    static targets = ["input", "panel", "listbox", "empty", "status"]

    static values = {
        url: String,
        minLength: { type: Number, default: 2 },
        delay: { type: Number, default: 250 },
        errorMessage: { type: String, default: "Search is not available right now. Try again." },
    }

    connect() {
        this.lifecycle = createControllerScope();
        this.activeIndex = -1;
        this.loadedTerm = null;
        this.responses = new Map();
        this.lifecycle.listen(document, "keydown", event => this.focusShortcut(event));
        this.lifecycle.listen(document, "click", event => {
            if (!this.element.contains(event.target)) this.close();
        });
        this.lifecycle.listen(document, "turbo:before-cache", () => this.reset());
    }

    disconnect() {
        this.request?.abort();
        this.responses?.clear();
        this.lifecycle?.dispose();
    }

    /** Focus the field on Ctrl+K or Cmd+K. */
    focusShortcut(event) {
        if (event.key?.toLowerCase() !== "k" || !(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) {
            return;
        }
        event.preventDefault();
        this.inputTarget.focus();
        this.inputTarget.select();
    }

    /** Schedule a search for the text now in the field. */
    queue() {
        window.clearTimeout(this.timer);
        this.request?.abort();
        const term = this.term();
        if (term.length < this.minLengthValue) {
            this.reset();
            return;
        }
        const cached = this.cached(term);
        if (cached !== null) {
            this.request = null;
            this.inputTarget.removeAttribute("aria-busy");
            this.render(cached, term);
            return;
        }
        this.timer = this.lifecycle.setTimeout(() => this.load(term), this.delayValue);
    }

    /** Load suggestions, ignoring any answer that a newer search has replaced. */
    async load(term) {
        const request = new AbortController();
        this.request = request;
        this.inputTarget.setAttribute("aria-busy", "true");
        try {
            const url = new URL(this.urlValue, window.location.href);
            url.searchParams.set("q", term);
            const response = await this.lifecycle.fetch(url, {
                headers: { Accept: "text/html", "X-Requested-With": "XMLHttpRequest" },
                credentials: "same-origin",
                signal: request.signal,
            });
            const html = response.ok || response.status === 429 ? await response.text() : "";
            if (this.request !== request || term !== this.term()) return;
            if (response.ok) this.remember(term, html);
            this.render(html, term);
        } catch (error) {
            if (error?.name === "AbortError" || this.request !== request) return;
            this.render("", term);
        } finally {
            if (this.request === request) this.inputTarget.removeAttribute("aria-busy");
        }
    }

    /** Show the server-rendered options, or a message when there are none. */
    render(html, term) {
        const template = document.createElement("template");
        template.innerHTML = html;
        const results = template.content.querySelector("[data-global-search-results]");
        const message = results?.dataset.message || this.errorMessageValue;

        this.listboxTarget.replaceChildren(...(results ? Array.from(results.children) : []));
        this.activeIndex = -1;
        this.inputTarget.removeAttribute("aria-activedescendant");
        this.loadedTerm = term;
        this.statusTarget.textContent = message;

        const hasOptions = this.options().length > 0;
        this.emptyTarget.textContent = hasOptions ? "" : message;
        this.emptyTarget.hidden = hasOptions;
        this.panelTarget.classList.add("show");
        this.inputTarget.setAttribute("aria-expanded", hasOptions ? "true" : "false");
    }

    /** Reopen the suggestions already loaded for the current text. */
    reopen() {
        if (this.loadedTerm !== null && this.loadedTerm === this.term() && this.options().length > 0) {
            this.panelTarget.classList.add("show");
            this.inputTarget.setAttribute("aria-expanded", "true");
        }
    }

    /** Keyboard handling for the combobox. */
    navigate(event) {
        const options = this.options();
        const open = this.panelTarget.classList.contains("show") && options.length > 0;
        switch (event.key) {
            case "ArrowDown":
            case "ArrowUp": {
                if (options.length === 0 || this.loadedTerm !== this.term()) return;
                event.preventDefault();
                if (!open) this.reopen();
                const step = event.key === "ArrowDown" ? 1 : -1;
                const start = this.activeIndex === -1 && step === -1 ? 0 : this.activeIndex;
                this.activate((start + step + options.length) % options.length);
                break;
            }
            case "Home":
            case "End":
                if (!open || this.activeIndex === -1) return;
                event.preventDefault();
                this.activate(event.key === "Home" ? 0 : options.length - 1);
                break;
            case "Enter":
                if (!open || this.activeIndex === -1) return;
                event.preventDefault();
                options[this.activeIndex].click();
                break;
            case "Escape":
                if (!this.panelTarget.classList.contains("show")) return;
                event.preventDefault();
                this.close();
                break;
            case "Tab":
                this.close();
                break;
        }
    }

    /** Mark one option as the active descendant of the field. */
    activate(index) {
        const options = this.options();
        options.forEach((option, position) => {
            const active = position === index;
            option.setAttribute("aria-selected", active ? "true" : "false");
            option.classList.toggle("active", active);
        });
        this.activeIndex = index;
        const option = options[index];
        this.inputTarget.setAttribute("aria-activedescendant", option.id);
        option.scrollIntoView?.({ block: "nearest" });
    }

    /** Hide the suggestions but keep them for reopening. */
    close() {
        this.panelTarget.classList.remove("show");
        this.inputTarget.setAttribute("aria-expanded", "false");
        this.inputTarget.removeAttribute("aria-activedescendant");
        this.options().forEach(option => {
            option.setAttribute("aria-selected", "false");
            option.classList.remove("active");
        });
        this.activeIndex = -1;
    }

    /** Hide and forget the suggestions. */
    reset() {
        window.clearTimeout(this.timer);
        this.request?.abort();
        this.request = null;
        this.close();
        this.listboxTarget.replaceChildren();
        this.emptyTarget.textContent = "";
        this.emptyTarget.hidden = true;
        this.statusTarget.textContent = "";
        this.loadedTerm = null;
        this.inputTarget.removeAttribute("aria-busy");
    }

    /** A kept answer for this text, or null when there is none or it is too old. */
    cached(term) {
        const entry = this.responses.get(term);
        if (!entry) return null;
        if (Date.now() - entry.at > CACHE_TTL_MS) {
            this.responses.delete(term);
            return null;
        }
        return entry.html;
    }

    /** Keep an answer, dropping the oldest once the limit is reached. */
    remember(term, html) {
        this.responses.delete(term);
        this.responses.set(term, { html, at: Date.now() });
        while (this.responses.size > CACHE_LIMIT) {
            this.responses.delete(this.responses.keys().next().value);
        }
    }

    term() {
        return this.inputTarget.value.trim().replace(/\s+/g, " ");
    }

    options() {
        return Array.from(this.listboxTarget.querySelectorAll(OPTION_SELECTOR));
    }
}

if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["global-search"] = GlobalSearchController;
