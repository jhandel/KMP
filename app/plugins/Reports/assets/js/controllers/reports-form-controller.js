import { Controller } from "@hotwired/stimulus";
import { evaluateCondition } from "../form-logic.js";

/**
 * Behavior of a rendered report form (element Reports.form_renderer): applies show rules and adds
 * and removes table rows.
 *
 * Hidden questions sit in a disabled fieldset, so the browser neither validates nor submits them.
 * Showing or hiding questions, and adding or removing rows, is announced through the status target.
 */
class ReportFormController extends Controller {
    static targets = ["status"];

    connect() {
        this.ready = false;
        this.element.querySelectorAll('[data-field-type="table"]').forEach((table) => this.updateTable(table));
        this.refresh();
        this.ready = true;
    }

    /** Re-apply every show rule in form order. */
    refresh() {
        const shown = [];
        const hidden = [];
        this.conditionals().forEach((wrapper) => {
            let rule = null;
            try {
                rule = JSON.parse(wrapper.dataset.showIf || "null");
            } catch {
                rule = null;
            }
            const show = evaluateCondition(rule, (key) => this.valueOf(key));
            if (show === !wrapper.hidden) return;
            wrapper.hidden = !show;
            wrapper.disabled = !show;
            (show ? shown : hidden).push(this.labelOf(wrapper));
        });
        if (!this.ready) return;
        const parts = [];
        if (shown.length) parts.push(`Now showing: ${shown.join(", ")}.`);
        if (hidden.length) parts.push(`Now hidden: ${hidden.join(", ")}.`);
        if (parts.length) this.announce(parts.join(" "));
    }

    /** Current answer of a question, or null when it is unanswered or hidden. */
    valueOf(key) {
        const field = this.element.querySelector(`[data-reports-form-target~="field"][data-field-key="${key}"]`);
        if (!field || field.closest('[data-reports-form-target~="conditional"][hidden]')) return null;
        const controls = [...field.querySelectorAll(`[data-answer-for="${key}"]`)];
        switch (field.dataset.fieldType) {
            case "yes_no": {
                const checked = controls.find((c) => c.checked);
                return checked ? checked.value === "1" : null;
            }
            case "radio":
                return controls.find((c) => c.checked)?.value ?? null;
            case "checklist":
                return controls.filter((c) => c.checked).map((c) => c.value);
            case "attestation":
                return controls[0]?.checked ? true : null;
            case "number": {
                const raw = controls[0]?.value ?? "";
                return raw === "" ? null : Number(raw);
            }
            case "table": {
                const count = this.rowsOf(field).length;
                return count > 0 ? count : null;
            }
            case "member":
            case "branch":
            case "office":
            case "gathering":
            case "activity":
                return field.querySelector('[data-ac-target="hidden"]')?.value || null;
            default:
                return controls[0]?.value ?? null;
        }
    }

    /** Add a row to the table whose Add button was pressed. */
    addRow(event) {
        const table = event.currentTarget.closest('[data-field-type="table"]');
        const rows = this.rowsOf(table);
        if (rows.length >= this.maxRows(table)) return;
        const template = table.querySelector("template[data-reports-form-row-template]");
        const index = Number(table.dataset.nextRow || rows.length);
        table.dataset.nextRow = String(index + 1);
        const html = template.innerHTML
            .replaceAll("__ROW__", String(index))
            .replaceAll("__NUMBER__", String(rows.length + 1));
        table.querySelector("[data-reports-form-rows]").insertAdjacentHTML("beforeend", html);
        this.updateTable(table);
        const added = this.rowsOf(table).at(-1);
        this.focusFirstControl(added);
        this.announce(this.text(table, "added", rows.length + 1));
        this.refresh();
    }

    /** Remove the row whose Remove button was pressed. Focus moves to the next row, or the Add button. */
    removeRow(event) {
        const row = event.currentTarget.closest("tr[data-reports-form-row]");
        const table = row.closest('[data-field-type="table"]');
        const rows = this.rowsOf(table);
        if (rows.length <= this.minRows(table)) return;
        const position = rows.indexOf(row);
        const neighbour = rows[position + 1] || rows[position - 1] || null;
        row.remove();
        this.updateTable(table);
        if (neighbour) {
            this.focusFirstControl(neighbour);
        } else {
            table.querySelector("[data-reports-form-add-row]")?.focus();
        }
        this.announce(this.text(table, "removed", position + 1));
        this.refresh();
    }

    /** Renumber rows and labels, and enable Add and Remove within the table's limits. */
    updateTable(table) {
        const rows = this.rowsOf(table);
        const min = this.minRows(table);
        rows.forEach((row, i) => {
            const n = i + 1;
            const number = row.querySelector("[data-reports-form-row-number]");
            if (number) number.textContent = this.text(table, "row", n);
            row.querySelectorAll("td[data-column-label]").forEach((cell) => {
                cell.querySelectorAll("label").forEach((label) => {
                    label.textContent = this.text(table, "cell", n, cell.dataset.columnLabel);
                });
            });
            const remove = row.querySelector("[data-reports-form-remove-row]");
            if (remove) {
                remove.textContent = this.text(table, "remove", n);
                remove.disabled = rows.length <= min;
            }
        });
        const add = table.querySelector("[data-reports-form-add-row]");
        if (add) add.disabled = rows.length >= this.maxRows(table);
        const empty = table.querySelector("[data-reports-form-empty]");
        if (empty) empty.hidden = rows.length > 0;
    }

    rowsOf(table) {
        return [...table.querySelectorAll("[data-reports-form-rows] > tr[data-reports-form-row]")];
    }

    minRows(table) {
        return Number(table.dataset.minRows || 0);
    }

    maxRows(table) {
        return table.dataset.maxRows === undefined ? Infinity : Number(table.dataset.maxRows);
    }

    text(table, name, n, label = "") {
        const fallback = { row: "Row {n}", cell: "{label}, row {n}", remove: "Remove row {n}", added: "Row {n} added.", removed: "Row {n} removed." };
        const key = `text${name.charAt(0).toUpperCase()}${name.slice(1)}`;
        return (table.dataset[key] || fallback[name]).replaceAll("{n}", String(n)).replaceAll("{label}", label);
    }

    focusFirstControl(container) {
        container?.querySelector("input:not([type=hidden]), select, textarea")?.focus();
    }

    conditionals() {
        return [...this.element.querySelectorAll('[data-reports-form-target~="conditional"]')];
    }

    labelOf(wrapper) {
        const named = wrapper.querySelector("h2, legend, label, h3");
        return (named?.textContent || "").replace(/\(required\)|Sensitive/g, "").replace(/\s+/g, " ").trim();
    }

    announce(message) {
        if (this.hasStatusTarget) {
            this.statusTarget.textContent = "";
            this.statusTarget.textContent = message;
        }
    }
}

if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["reports-form"] = ReportFormController;

export default ReportFormController;
