import { Controller } from "@hotwired/stimulus";

/**
 * Designer tab "Who files and who receives" (element Reports.form_catalog).
 *
 * Builds the editor from the saved catalog settings: listing and steward access, filing rules, what each report
 * is about (its anchor), the owning office (`route_to`), extra recipients with an optional condition, and the
 * routing tester. Settings are kept as one object in the stored shape and sent as JSON; the server checks and
 * cleans them (CatalogSettings). Every control has a visible label, groups are fieldsets with legends, and
 * adding, removing or moving an item is announced and keeps focus in place.
 */

const PICKER_TYPES = ["branch", "office", "gathering", "activity", "member"];
const OPTION_TYPES = ["select", "radio", "checklist", "yes_no"];
const ROUTE_ANSWER_TYPES = ["select", "radio", "yes_no", "activity"];

// Ids restart at every render, so a control keeps its id when the editor is rebuilt and focus can return to it.
let uid = 0;
const nextId = (prefix) => `catalog-${prefix}-${++uid}`;
const clone = (value) => JSON.parse(JSON.stringify(value));

/** Create an element. `text` sets textContent; other keys are properties, `data`/`aria` maps become attributes. */
function h(tag, props = {}, children = []) {
    const el = document.createElement(tag);
    for (const [key, value] of Object.entries(props)) {
        if (value === undefined || value === null) continue;
        if (key === "text") el.textContent = value;
        else if (key === "data") Object.entries(value).forEach(([k, v]) => el.setAttribute(`data-${k}`, v));
        else if (key === "aria") Object.entries(value).forEach(([k, v]) => el.setAttribute(`aria-${k}`, v));
        else if (key === "on") Object.entries(value).forEach(([evt, fn]) => el.addEventListener(evt, fn));
        else el[key] = value;
    }
    (Array.isArray(children) ? children : [children]).forEach((child) => {
        if (child === null || child === undefined || child === false) return;
        el.append(child instanceof Node ? child : document.createTextNode(String(child)));
    });
    return el;
}

class ReportsCatalogSettingsController extends Controller {
    static targets = ["editor", "errors", "status", "tester", "testResult"];
    static values = {
        settings: Object,
        choices: Object,
        editable: Boolean,
        saveUrl: String,
        testUrl: String,
    };

    connect() {
        this.state = this.normalize(this.settingsValue || {});
        this.sample = { branch_id: "", office_id: "", answers: {} };
        this.render();
    }

    // ----- state ---------------------------------------------------------------------------------------------

    normalize(settings) {
        return {
            catalog_enabled: !!settings.catalog_enabled,
            steward_can_view: !!settings.steward_can_view,
            filing_rules: Array.isArray(settings.filing_rules) ? clone(settings.filing_rules) : [],
            anchor: settings.anchor ? clone(settings.anchor) : { type: "branch" },
            route_to: settings.route_to ? clone(settings.route_to) : null,
            extra_recipients: Array.isArray(settings.extra_recipients) ? clone(settings.extra_recipients) : [],
        };
    }

    /** Settings as sent to the server. */
    payload() {
        return clone(this.state);
    }

    get choices() {
        return this.choicesValue || {};
    }

    questions(types = null) {
        const all = this.choices.questions || [];
        return types ? all.filter((q) => types.includes(q.type)) : all;
    }

    question(key) {
        return (this.choices.questions || []).find((q) => q.key === key) || null;
    }

    nameOf(list, id) {
        const found = (this.choices[list] || []).find(([value]) => String(value) === String(id));
        return found ? found[1] : String(id);
    }

    // ----- rendering -----------------------------------------------------------------------------------------

    /** Rebuild the editor and tester, keeping focus on the control with the same id when there is one. */
    render(focusId = null) {
        const activeId = focusId || document.activeElement?.id || null;
        uid = 0;
        this.editorTarget.replaceChildren(this.wrapEditable([
            this.listingSection(),
            this.rulesSection(),
            this.anchorSection(),
            this.routeSection(),
            this.recipientsSection(),
        ]));
        this.renderTester();
        if (activeId) {
            const target = this.element.querySelector(`#${CSS.escape(activeId)}`);
            if (target) target.focus();
        }
    }

    wrapEditable(children) {
        const box = h("fieldset", { className: "border-0 p-0 m-0", disabled: !this.editableValue }, children);
        box.setAttribute("role", "none");
        return box;
    }

    section(title, help, children) {
        const id = nextId("section");
        return h("fieldset", { className: "mb-4" }, [
            h("legend", { className: "h5", id, text: title }),
            help ? h("p", { className: "small text-body-secondary", text: help }) : null,
            ...children,
        ]);
    }

    checkbox(label, checked, onChange, help = null) {
        const id = nextId("check");
        const helpId = help ? `${id}-help` : null;
        return h("div", { className: "form-check mb-2" }, [
            h("input", {
                className: "form-check-input", type: "checkbox", id, checked: !!checked,
                aria: helpId ? { describedby: helpId } : undefined,
                on: { change: (e) => onChange(e.target.checked) },
            }),
            h("label", { className: "form-check-label", htmlFor: id, text: label }),
            help ? h("div", { className: "form-text", id: helpId, text: help }) : null,
        ]);
    }

    select(label, options, value, onChange, { help = null, emptyLabel = null, id = null, small = false } = {}) {
        id = id || nextId("select");
        const helpId = help ? `${id}-help` : null;
        const select = h("select", {
            className: small ? "form-select form-select-sm" : "form-select", id,
            aria: helpId ? { describedby: helpId } : undefined,
            on: { change: (e) => onChange(e.target.value) },
        });
        if (emptyLabel !== null) select.append(h("option", { value: "", text: emptyLabel }));
        options.forEach(([optionValue, optionLabel]) => {
            select.append(h("option", {
                value: String(optionValue), text: optionLabel, selected: String(optionValue) === String(value ?? ""),
            }));
        });
        return h("div", { className: "mb-2" }, [
            h("label", { className: "form-label", htmlFor: id, text: label }),
            select,
            help ? h("div", { className: "form-text", id: helpId, text: help }) : null,
        ]);
    }

    multiSelect(label, options, values, onChange, help = null) {
        const id = nextId("multi");
        const helpId = `${id}-help`;
        const chosen = (values || []).map(String);
        const select = h("select", {
            className: "form-select", id, multiple: true, size: Math.min(8, Math.max(3, options.length)),
            aria: { describedby: helpId },
            on: { change: (e) => onChange([...e.target.selectedOptions].map((o) => Number(o.value))) },
        });
        options.forEach(([optionValue, optionLabel]) => {
            select.append(h("option", { value: String(optionValue), text: optionLabel, selected: chosen.includes(String(optionValue)) }));
        });
        return h("div", { className: "mb-2" }, [
            h("label", { className: "form-label", htmlFor: id, text: label }),
            select,
            h("div", { className: "form-text", id: helpId, text: help || "Hold Ctrl (or Cmd) to choose more than one." }),
        ]);
    }

    textInput(label, value, onChange, { type = "text", help = null, maxLength = null } = {}) {
        const id = nextId("text");
        const helpId = help ? `${id}-help` : null;
        return h("div", { className: "mb-2" }, [
            h("label", { className: "form-label", htmlFor: id, text: label }),
            h("input", {
                className: "form-control", type, id, value: value ?? "", maxLength: maxLength || undefined,
                aria: helpId ? { describedby: helpId } : undefined,
                on: { change: (e) => onChange(e.target.value) },
            }),
            help ? h("div", { className: "form-text", id: helpId, text: help }) : null,
        ]);
    }

    radios(legend, options, value, onChange) {
        const name = nextId("radio");
        return h("fieldset", { className: "mb-2" }, [
            h("legend", { className: "form-label fs-6", text: legend }),
            ...options.map(([optionValue, optionLabel]) => {
                const id = `${name}-${optionValue}`;
                return h("div", { className: "form-check" }, [
                    h("input", {
                        className: "form-check-input", type: "radio", name, id, value: optionValue,
                        checked: String(optionValue) === String(value ?? ""),
                        on: { change: () => onChange(optionValue) },
                    }),
                    h("label", { className: "form-check-label", htmlFor: id, text: optionLabel }),
                ]);
            }),
        ]);
    }

    button(text, onClick, { className = "btn btn-outline-secondary btn-sm", label = null, id = null } = {}) {
        return h("button", {
            type: "button", className, text, id: id || undefined,
            aria: label ? { label } : undefined,
            on: { click: onClick },
        });
    }

    /** An ordered list of offices with move up, remove and add. `key` keeps its ids stable across renders. */
    officeList(key, label, ids, onChange, help = null) {
        const offices = (ids || []).map(Number);
        const listId = `catalog-offices-${key}`;
        const addId = `${listId}-add`;
        const items = offices.map((officeId, i) => {
            const name = this.nameOf("offices", officeId);
            return h("li", { className: "list-group-item d-flex justify-content-between align-items-center gap-2" }, [
                h("span", { text: `${i + 1}. ${name}` }),
                h("span", { className: "d-flex gap-1" }, [
                    i > 0 ? this.button("Move up", () => {
                        const next = [...offices];
                        [next[i - 1], next[i]] = [next[i], next[i - 1]];
                        onChange(next);
                        this.announce(`${name} moved up.`);
                        this.render(i - 1 > 0 ? `${listId}-up-${i - 1}` : `${listId}-remove-0`);
                    }, { label: `Move ${name} up`, id: `${listId}-up-${i}` }) : null,
                    this.button("Remove", () => {
                        onChange(offices.filter((_, j) => j !== i));
                        this.announce(`${name} removed.`);
                        this.render(addId);
                    }, { label: `Remove ${name}`, className: "btn btn-outline-danger btn-sm", id: `${listId}-remove-${i}` }),
                ]),
            ]);
        });
        let pending = "";
        const available = (this.choices.offices || []).filter(([id]) => !offices.includes(Number(id)));
        return h("fieldset", { className: "mb-3" }, [
            h("legend", { className: "form-label fs-6", text: label }),
            help ? h("p", { className: "form-text mt-0", text: help }) : null,
            offices.length
                ? h("ol", { className: "list-group mb-2", id: listId, aria: { label } }, items)
                : h("p", { className: "small text-body-secondary mb-2", text: "No offices yet." }),
            h("div", { className: "d-flex flex-wrap gap-2 align-items-end" }, [
                h("div", { className: "flex-grow-1" }, [
                    this.select("Add an office", available, "", (value) => { pending = value; }, { emptyLabel: "Choose an office…", id: addId, small: true }),
                ]),
                h("div", { className: "mb-2" }, [this.button("Add", () => {
                    if (!pending) {
                        this.announce("Choose an office to add first.");
                        return;
                    }
                    onChange([...offices, Number(pending)]);
                    this.announce(`${this.nameOf("offices", pending)} added.`);
                    this.render(addId);
                }, { label: `Add the chosen office to ${label}` })]),
            ]),
        ]);
    }

    // ----- sections ------------------------------------------------------------------------------------------

    listingSection() {
        return this.section("Listing", null, [
            this.checkbox("List this form under File a report", this.state.catalog_enabled, (checked) => {
                this.state.catalog_enabled = checked;
            }, "Only members who match a filing rule see it. A form is listed once it has a published version."),
            this.checkbox("Stewards of the report's gathering can read its reports", this.state.steward_can_view, (checked) => {
                this.state.steward_can_view = checked;
            }, "Stewards never see sensitive answers."),
        ]);
    }

    rulesSection() {
        const rules = this.state.filing_rules;
        const addId = "catalog-add-rule";
        return this.section("Who can file it", "A member who matches any rule can file the form. The server checks again when they submit.", [
            ...rules.map((rule, i) => this.ruleEditor(rule, i, addId)),
            this.button("Add a filing rule", () => {
                rules.push({ type: "any_member" });
                this.announce(`Filing rule ${rules.length} added.`);
                this.render(addId);
            }, { id: addId, className: "btn btn-outline-primary btn-sm" }),
        ]);
    }

    ruleEditor(rule, i, addId) {
        const rules = this.state.filing_rules;
        const typeLabel = (this.choices.rules || []).find(([key]) => key === rule.type)?.[1] || "Rule";
        const body = [];
        body.push(this.select("Who it allows", this.choices.rules || [], rule.type, (value) => {
            rules[i] = { type: value };
            this.render();
        }));
        if (rule.type === "holds_office") {
            body.push(this.multiSelect("Offices", this.choices.offices || [], rule.office_ids, (ids) => { rule.office_ids = ids; }));
            body.push(this.multiSelect("Or any office in these departments", this.choices.departments || [], rule.department_ids, (ids) => { rule.department_ids = ids; }));
            body.push(this.checkbox("Include their deputies", rule.include_deputies, (checked) => { rule.include_deputies = checked; }));
            body.push(this.typeChecks("Only at these branch types (none means any)", rule.branch_types, (types) => { rule.branch_types = types; }));
        } else if (rule.type === "warranted_officer") {
            body.push(this.multiSelect("Only in these departments (none means any)", this.choices.departments || [], rule.department_ids, (ids) => { rule.department_ids = ids; }));
        } else if (rule.type === "authorized_for_activity") {
            body.push(this.multiSelect("Activities", this.choices.activities || [], rule.activity_ids, (ids) => { rule.activity_ids = ids; }));
        } else if (rule.type === "responsible_staff") {
            body.push(this.multiSelect("Gathering activities (none means any)", this.choices.gathering_activities || [], rule.gathering_activity_ids, (ids) => { rule.gathering_activity_ids = ids; }));
            body.push(this.textInput("Days after the gathering ends", rule.days_after ?? 30, (value) => {
                rule.days_after = /^\d+$/.test(String(value).trim()) ? Number(value) : value;
            }, { type: "number", help: "Staff marked responsible can file from when the gathering starts until this many days after it ends." }));
        } else if (rule.type === "any_member") {
            body.push(this.checkbox("Only members with a current membership", rule.require_membership, (checked) => { rule.require_membership = checked; }));
        }
        body.push(this.button("Remove this rule", () => {
            rules.splice(i, 1);
            this.announce(`Filing rule ${i + 1} removed.`);
            this.render(addId);
        }, { className: "btn btn-outline-danger btn-sm", label: `Remove filing rule ${i + 1}` }));
        return h("fieldset", { className: "border rounded p-3 mb-3" }, [
            h("legend", { className: "fs-6 float-none w-auto px-1 mb-0", text: `Rule ${i + 1}: ${typeLabel}` }),
            ...body,
        ]);
    }

    typeChecks(legend, values, onChange) {
        const chosen = new Set(values || []);
        return h("fieldset", { className: "mb-2" }, [
            h("legend", { className: "form-label fs-6", text: legend }),
            h("div", { className: "d-flex flex-wrap gap-3" }, (this.choices.branch_types || []).map((type) => {
                const id = nextId("type");
                return h("div", { className: "form-check" }, [
                    h("input", {
                        className: "form-check-input", type: "checkbox", id, checked: chosen.has(type),
                        on: { change: (e) => {
                            if (e.target.checked) chosen.add(type); else chosen.delete(type);
                            onChange([...chosen]);
                        } },
                    }),
                    h("label", { className: "form-check-label", htmlFor: id, text: type }),
                ]);
            })),
        ]);
    }

    anchorSection() {
        const anchor = this.state.anchor;
        const body = [this.radios("Each report is about", this.choices.anchors || [], anchor.type, (value) => {
            this.state.anchor = { type: value };
            this.render();
        })];
        const pickers = (type) => this.questions([type]).map((q) => [q.key, q.label]);
        if (anchor.type === "gathering") {
            body.push(this.select("Gathering question", pickers("gathering"), anchor.field, (value) => {
                anchor.field = value || undefined;
                this.render();
            }, { emptyLabel: "Ask before the report starts", help: "The filer chooses a gathering; gatherings they are staff on are listed first." }));
            body.push(this.select("Branch question", pickers("branch"), anchor.branch_field, (value) => {
                anchor.branch_field = value || undefined;
                this.render();
            }, { emptyLabel: "Use the gathering's host branch", help: "Use a branch question when a group other than the host runs the activity." }));
        } else if (anchor.type === "branch") {
            body.push(this.select("Branch question", pickers("branch"), anchor.field, (value) => {
                anchor.field = value || undefined;
                this.render();
            }, { emptyLabel: "Ask before the report starts (the filer's home branch first)" }));
        } else if (anchor.type === "office") {
            body.push(h("p", { className: "small text-body-secondary", text: "The filer chooses one of the offices they hold before starting. That office owns the report unless you choose another below." }));
        }
        return this.section("What each report is about", "The owning office is found at this branch, or the nearest branch above it where the office can exist.", body);
    }

    routeSection() {
        const route = this.state.route_to;
        const by = route?.by || "";
        const emptyLabel = this.state.anchor.type === "office" ? "The office the filer files as" : "Not set";
        const body = [this.select("Owning office", this.choices.routes || [], by, (value) => {
            this.state.route_to = value ? { by: value } : null;
            this.render();
        }, { emptyLabel })];
        if (route?.by === "office") {
            body.push(this.officeList("route", "Offices, in order", route.office_ids, (ids) => { route.office_ids = ids; },
                "At each branch from the report's branch up, the first listed office that can exist there owns the report. List Local, Regional and Kingdom offices to find the right level."));
        } else if (route?.by === "answer") {
            body.push(this.select("Question", this.questions(ROUTE_ANSWER_TYPES).map((q) => [q.key, q.label]), route.field, (value) => {
                route.field = value;
                route.map = {};
                delete route.group_map;
                this.render();
            }, { emptyLabel: "Choose a question…" }));
            const q = this.question(route.field);
            if (q && q.type === "activity") {
                route.group_map = route.group_map || {};
                (this.choices.activity_groups || []).forEach(([groupId, groupName]) => {
                    body.push(this.officeList(`group-${groupId}`, `Activities in ${groupName}`, route.group_map[groupId], (ids) => {
                        if (ids.length) route.group_map[groupId] = ids; else delete route.group_map[groupId];
                    }));
                });
            } else if (q) {
                route.map = route.map || {};
                q.options.forEach(([value, label], n) => {
                    body.push(this.officeList(`answer-${n}`, `When the answer is "${label}"`, route.map[value], (ids) => {
                        if (ids.length) route.map[value] = ids; else delete route.map[value];
                    }));
                });
            }
        } else if (route?.by === "picked_office") {
            body.push(this.select("Office question", this.questions(["office"]).map((q) => [q.key, q.label]), route.field, (value) => {
                route.field = value;
            }, { emptyLabel: "Choose a question…" }));
            body.push(this.radios("Send the report to", [["office", "That office"], ["reports_to", "The office above it, which appoints it"]], route.target || "office", (value) => {
                route.target = value;
            }));
            body.push(this.select("Branch question", this.questions(["branch"]).map((q) => [q.key, q.label]), route.branch_field, (value) => {
                route.branch_field = value || undefined;
            }, { emptyLabel: "The report's branch" }));
        }
        if (route) {
            body.push(this.officeList("fallback", "If none of those apply, send it to", route.fallback_office_ids, (ids) => {
                if (ids.length) route.fallback_office_ids = ids; else delete route.fallback_office_ids;
            }, "Optional. Without a fallback, a report that matches no office can't be submitted."));
        }
        return this.section("Office that owns each report", "The owning office receives the report; the office above it gets a copy, and offices further up see it in their daily summary.", body);
    }

    recipientsSection() {
        const list = this.state.extra_recipients;
        const addId = "catalog-add-recipient";
        return this.section("Who else receives it", "Copies to other offices or mailboxes, always or only when a condition holds.", [
            ...list.map((recipient, i) => this.recipientEditor(recipient, i, addId)),
            this.button("Add a recipient", () => {
                list.push({ office_id: null, branch: "same_branch" });
                this.announce(`Recipient ${list.length} added.`);
                this.render(addId);
            }, { id: addId, className: "btn btn-outline-primary btn-sm" }),
        ]);
    }

    recipientEditor(recipient, i, addId) {
        const list = this.state.extra_recipients;
        const isAddress = Object.prototype.hasOwnProperty.call(recipient, "address");
        const body = [this.radios("Send to", [["office", "An office"], ["address", "An email address"]], isAddress ? "address" : "office", (value) => {
            const when = recipient.when;
            list[i] = value === "address" ? { address: "", label: "" } : { office_id: null, branch: "same_branch" };
            if (when) list[i].when = when;
            this.render();
        })];
        if (isAddress) {
            body.push(this.textInput("Email address", recipient.address, (value) => { recipient.address = value.trim(); }, { type: "email" }));
            body.push(this.textInput("Name filers see", recipient.label, (value) => { recipient.label = value.trim(); }, { maxLength: 100, help: "For example, Office Application Coordinator." }));
        } else {
            body.push(this.select("Office", this.choices.offices || [], recipient.office_id, (value) => {
                recipient.office_id = value ? Number(value) : null;
            }, { emptyLabel: "Choose an office…" }));
            body.push(this.select("At which branch", this.choices.branch_resolutions || [], recipient.branch || "same_branch", (value) => {
                recipient.branch = value;
                if (value !== "ancestor_of_type") delete recipient.branch_type;
                if (value === "kingdom") delete recipient.field;
                this.render();
            }));
            if (recipient.branch === "ancestor_of_type") {
                body.push(this.select("Branch type", (this.choices.branch_types || []).map((t) => [t, t]), recipient.branch_type, (value) => {
                    recipient.branch_type = value;
                }, { emptyLabel: "Choose a type…", help: "Skipped when there is no branch of this type above." }));
            }
            if (recipient.branch !== "kingdom") {
                body.push(this.select("Starting from", this.questions(["branch"]).map((q) => [q.key, `The answer to "${q.label}"`]), recipient.field, (value) => {
                    recipient.field = value || undefined;
                }, { emptyLabel: "The owning office's branch" }));
            }
        }
        body.push(this.conditionEditor(recipient));
        body.push(this.button("Remove this recipient", () => {
            list.splice(i, 1);
            this.announce(`Recipient ${i + 1} removed.`);
            this.render(addId);
        }, { className: "btn btn-outline-danger btn-sm", label: `Remove recipient ${i + 1}` }));
        return h("fieldset", { className: "border rounded p-3 mb-3" }, [
            h("legend", { className: "fs-6 float-none w-auto px-1 mb-0", text: `Recipient ${i + 1}` }),
            ...body,
        ]);
    }

    /** One condition: always, an answer test, the branch's type, or whether the branch is under another. */
    conditionEditor(recipient) {
        const when = recipient.when || null;
        let kind = "always";
        if (when && (when.all || when.any)) kind = "custom";
        else if (when && when.branch_type_in) kind = "branch_type";
        else if (when && when.under_branch !== undefined) kind = "under_branch";
        else if (when) kind = "answer";
        const kinds = [["always", "Always"], ["answer", "When an answer is…"], ["branch_type", "When the branch is of a type"], ["under_branch", "When the branch is under a branch"]];
        if (kind === "custom") kinds.push(["custom", "A combined condition (kept as it is)"]);
        const body = [this.select("When", kinds, kind, (value) => {
            if (value === "always") delete recipient.when;
            else if (value === "answer") recipient.when = { field: "", equals: "" };
            else if (value === "branch_type") recipient.when = { branch_type_in: [] };
            else if (value === "under_branch") recipient.when = { under_branch: null };
            this.render();
        })];
        const branchQuestion = () => this.select("Branch to check", this.questions(["branch"]).map((q) => [q.key, `The answer to "${q.label}"`]), when.field, (value) => {
            when.field = value || undefined;
        }, { emptyLabel: "The owning office's branch" });
        if (kind === "answer") {
            const testable = this.questions().filter((q) => !["attestation", "table"].includes(q.type));
            body.push(this.select("Question", testable.map((q) => [q.key, q.label]), when.field, (value) => {
                recipient.when = { field: value, equals: "" };
                this.render();
            }, { emptyLabel: "Choose a question…" }));
            const q = this.question(when.field);
            if (q) {
                const test = when.not_empty ? "not_empty" : (when.includes !== undefined ? "includes" : "equals");
                const tests = q.type === "checklist" ? [["includes", "includes"], ["not_empty", "has any answer"]] : [["equals", "is"], ["not_empty", "is answered"]];
                body.push(this.select("Test", tests, test, (value) => {
                    recipient.when = value === "not_empty" ? { field: q.key, not_empty: true } : { field: q.key, [value]: "" };
                    this.render();
                }));
                if (test !== "not_empty") {
                    const current = when[test];
                    if (q.type === "yes_no") {
                        body.push(this.select("Answer", [["1", "Yes"], ["0", "No"]], current === true ? "1" : current === false ? "0" : "", (value) => {
                            when[test] = value === "1";
                        }, { emptyLabel: "Choose…" }));
                    } else if (OPTION_TYPES.includes(q.type)) {
                        body.push(this.select("Answer", q.options, current, (value) => { when[test] = value; }, { emptyLabel: "Choose…" }));
                    } else if (PICKER_TYPES.includes(q.type) && q.type !== "member" && q.type !== "gathering") {
                        const list = { branch: "branches", office: "offices", activity: "activities" }[q.type];
                        body.push(this.select("Answer", this.choices[list] || [], current, (value) => { when[test] = value ? Number(value) : ""; }, { emptyLabel: "Choose…" }));
                    } else {
                        body.push(this.textInput("Answer", current, (value) => {
                            when[test] = q.type === "number" && value !== "" && !Number.isNaN(Number(value)) ? Number(value) : value;
                        }));
                    }
                }
            }
        } else if (kind === "branch_type") {
            body.push(this.typeChecks("Branch types", when.branch_type_in, (types) => { when.branch_type_in = types; }));
            body.push(branchQuestion());
        } else if (kind === "under_branch") {
            body.push(this.select("Under this branch", this.choices.branches || [], when.under_branch, (value) => {
                when.under_branch = value ? Number(value) : null;
            }, { emptyLabel: "Choose a branch…", help: "Includes the branch itself." }));
            body.push(branchQuestion());
        } else if (kind === "custom") {
            body.push(h("p", { className: "small text-body-secondary", text: "This condition combines several tests and was set up outside the designer. It is kept unchanged." }));
        }
        return h("div", { className: "border-start ps-3 mb-2" }, body);
    }

    // ----- tester --------------------------------------------------------------------------------------------

    /** Questions the settings refer to, so the tester asks only for those answers. */
    referencedQuestions() {
        const keys = new Set();
        const route = this.state.route_to || {};
        ["field", "branch_field"].forEach((k) => route[k] && keys.add(route[k]));
        const walk = (when) => {
            if (!when || typeof when !== "object") return;
            (when.all || when.any || []).forEach(walk);
            if (when.field) keys.add(when.field);
        };
        this.state.extra_recipients.forEach((r) => {
            if (r.field) keys.add(r.field);
            walk(r.when);
        });
        return [...keys].map((key) => this.question(key)).filter(Boolean);
    }

    renderTester() {
        if (!this.hasTesterTarget) return;
        const nodes = [this.select("Branch the report is about", this.choices.branches || [], this.sample.branch_id, (value) => {
            this.sample.branch_id = value;
        }, { emptyLabel: "Choose a branch…", id: "catalog-test-branch" })];
        if (this.state.anchor.type === "office") {
            nodes.push(this.select("Office filed as", this.choices.offices || [], this.sample.office_id, (value) => {
                this.sample.office_id = value;
            }, { emptyLabel: "Choose an office…", id: "catalog-test-office" }));
        }
        this.referencedQuestions().forEach((q) => {
            const id = `catalog-test-answer-${q.key}`;
            const set = (value) => { this.sample.answers[q.key] = value; };
            const current = this.sample.answers[q.key] ?? "";
            if (q.type === "yes_no") nodes.push(this.select(q.label, [["1", "Yes"], ["0", "No"]], current, set, { emptyLabel: "No answer", id }));
            else if (q.type === "checklist") nodes.push(this.select(q.label, q.options, current, (value) => set(value ? [value] : []), { emptyLabel: "No answer", id }));
            else if (OPTION_TYPES.includes(q.type)) nodes.push(this.select(q.label, q.options, current, set, { emptyLabel: "No answer", id }));
            else if (q.type === "branch") nodes.push(this.select(q.label, this.choices.branches || [], current, set, { emptyLabel: "No answer", id }));
            else if (q.type === "office") nodes.push(this.select(q.label, this.choices.offices || [], current, set, { emptyLabel: "No answer", id }));
            else if (q.type === "activity") nodes.push(this.select(q.label, this.choices.activities || [], current, set, { emptyLabel: "No answer", id }));
            else nodes.push(this.textInput(q.label, current, set));
        });
        nodes.push(this.button("Show who receives it", () => this.test(), { className: "btn btn-outline-primary", id: "catalog-test-run" }));
        this.testerTarget.replaceChildren(...nodes);
    }

    async test() {
        if (!this.sample.branch_id) {
            this.testResultTarget.textContent = "Choose a branch first.";
            return;
        }
        this.testResultTarget.setAttribute("aria-busy", "true");
        try {
            const response = await fetch(this.testUrlValue, {
                method: "POST",
                headers: this.headers("text/html"),
                body: JSON.stringify({ settings: this.payload(), ...this.sample }),
                credentials: "same-origin",
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            this.testResultTarget.innerHTML = await response.text();
        } catch {
            this.testResultTarget.textContent = "The tester isn't available right now. Try again.";
        } finally {
            this.testResultTarget.setAttribute("aria-busy", "false");
        }
    }

    // ----- saving --------------------------------------------------------------------------------------------

    async save() {
        this.hideErrors();
        this.announce("Saving…");
        try {
            const response = await fetch(this.saveUrlValue, {
                method: "POST",
                headers: this.headers("application/json"),
                body: JSON.stringify({ settings: this.payload() }),
                credentials: "same-origin",
            });
            const body = await response.json().catch(() => ({}));
            if (!response.ok) {
                this.showErrors(body.errors || [{ message: "The settings were not saved. Try again." }]);
                this.announce("Not saved.");
                return;
            }
            this.state = this.normalize(body.settings || this.state);
            this.render();
            this.announce(body.message || "Saved.");
        } catch {
            this.showErrors([{ message: "The settings were not saved: the server couldn't be reached." }]);
            this.announce("Not saved.");
        }
    }

    headers(accept) {
        return {
            "Content-Type": "application/json",
            Accept: accept,
            "X-Requested-With": "XMLHttpRequest",
            "X-CSRF-Token": document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "",
        };
    }

    showErrors(errors) {
        this.errorsTarget.replaceChildren(
            h("p", { className: "mb-1", text: "The settings were not saved:" }),
            h("ul", { className: "mb-0" }, errors.map((e) => h("li", { text: e.message }))),
        );
        this.errorsTarget.hidden = false;
        this.errorsTarget.focus();
    }

    hideErrors() {
        this.errorsTarget.hidden = true;
        this.errorsTarget.replaceChildren();
    }

    announce(message) {
        if (!this.hasStatusTarget) return;
        this.statusTarget.textContent = "";
        this.statusTarget.textContent = message;
    }
}

if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["reports-catalog-settings"] = ReportsCatalogSettingsController;

export default ReportsCatalogSettingsController;
