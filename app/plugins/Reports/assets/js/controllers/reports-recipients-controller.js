import { Controller } from "@hotwired/stimulus";

/**
 * "Who receives this report" on a filing page (element Reports.filing_body). Sends the answers so far to the
 * server, which works out the owning office and recipients with the same rules it uses on submit, and shows
 * the list it returns. The list is a polite live region and is replaced only when it changes.
 */
class ReportsRecipientsController extends Controller {
    static targets = ["list"];
    static values = { url: String };

    connect() {
        this.timer = null;
        this.request = null;
        this.refresh();
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
    }

    /** Refresh after the filer pauses, so a burst of changes sends one request. */
    refresh() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.load(), 400);
    }

    async load() {
        if (!this.hasListTarget || !this.urlValue) return;
        this.request?.abort();
        this.request = new AbortController();
        const data = new FormData(this.element);
        data.delete("intent");
        this.listTarget.setAttribute("aria-busy", "true");
        try {
            const response = await fetch(this.urlValue, {
                method: "POST",
                body: data,
                headers: { Accept: "text/html", "X-Requested-With": "XMLHttpRequest" },
                signal: this.request.signal,
                credentials: "same-origin",
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const html = (await response.text()).trim();
            if (html !== this.listTarget.innerHTML.trim()) {
                this.listTarget.innerHTML = html;
            }
        } catch (error) {
            if (error.name === "AbortError") return;
            this.listTarget.textContent = "Who receives this report can't be shown right now. It is worked out again when you submit.";
        } finally {
            this.listTarget.setAttribute("aria-busy", "false");
        }
    }
}

if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["reports-recipients"] = ReportsRecipientsController;

export default ReportsRecipientsController;
