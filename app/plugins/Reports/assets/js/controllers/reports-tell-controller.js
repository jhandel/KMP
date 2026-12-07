import { Controller } from "@hotwired/stimulus";

/**
 * "Tell other members" on a filing page (element Reports.filing_body). Picking a member in the search adds
 * them to the list, which posts as `tell[]` with the report; each entry has a Remove button. Changes are
 * announced in a status region, and focus goes back to the search box.
 */
class ReportsTellController extends Controller {
    static targets = ["list", "item", "empty", "status"];
    static values = { max: { type: Number, default: 20 } };

    /** A member was chosen in the search (`autocomplete.change`); clearing the box fires it with no value. */
    picked(event) {
        const value = String(event.detail?.value ?? "").trim();
        const name = String(event.detail?.textValue ?? "").trim();
        if (value === "" || name === "") return;
        const search = event.target;
        if (this.itemTargets.some((item) => item.dataset.member === value)) {
            this.say(`${name} is already on the list.`);
        } else if (this.itemTargets.length >= this.maxValue) {
            this.say(`You can tell at most ${this.maxValue} members. Remove one to add ${name}.`);
        } else {
            this.listTarget.append(this.entry(value, name));
            this.refreshEmpty();
            this.say(`${name} added. ${this.countText()}`);
        }
        // The search finishes its own selection first, then is emptied for the next member.
        setTimeout(() => this.resetSearch(search), 0);
    }

    remove(event) {
        const item = event.currentTarget.closest("[data-reports-tell-target='item']");
        if (!item) return;
        const name = item.querySelector("span")?.textContent.trim() ?? "";
        item.remove();
        this.refreshEmpty();
        this.say(`${name} removed. ${this.countText()}`);
        this.element.querySelector("[data-ac-target='input']")?.focus();
    }

    /** One list entry, built from text so a name is never read as markup. */
    entry(value, name) {
        const item = document.createElement("li");
        item.className = "d-flex align-items-center gap-2 mb-1";
        item.dataset.reportsTellTarget = "item";
        item.dataset.member = value;
        const label = document.createElement("span");
        label.textContent = name;
        const input = document.createElement("input");
        input.type = "hidden";
        input.name = "tell[]";
        input.value = value;
        const button = document.createElement("button");
        button.type = "button";
        button.className = "btn btn-sm btn-outline-secondary";
        button.dataset.action = "reports-tell#remove";
        button.setAttribute("aria-label", `Remove ${name}`);
        button.textContent = "Remove";
        item.append(label, input, button);
        return item;
    }

    resetSearch(search) {
        const picker = this.application?.getControllerForElementAndIdentifier(search, "ac");
        if (picker?.clear) {
            picker.clear();
            picker.inputTarget?.focus();
        }
    }

    refreshEmpty() {
        if (this.hasEmptyTarget) this.emptyTarget.hidden = this.itemTargets.length > 0;
    }

    countText() {
        const count = this.itemTargets.length;
        if (count === 0) return "Nobody else will be told.";
        return count === 1 ? "1 member will be told." : `${count} members will be told.`;
    }

    say(message) {
        if (this.hasStatusTarget) this.statusTarget.textContent = message;
    }
}

if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["reports-tell"] = ReportsTellController;

export default ReportsTellController;
