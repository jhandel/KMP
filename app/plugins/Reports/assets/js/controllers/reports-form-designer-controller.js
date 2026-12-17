import { Controller } from "@hotwired/stimulus";
import {
    OPTION_TYPES,
    TABLE_COLUMN_TYPES,
    allKeys,
    describeCondition,
    describeRule,
    earlierInputFields,
    fieldLabel,
    fieldsByKey,
    flattenItems,
    isInputType,
    isValidKey,
    keyFromLabel,
    moveField,
    moveInList,
    newField,
    ruleProblems,
    testsForType,
} from "../form-logic.js";
import { applyBlockEdit, blockProperties, newDataBlock, questionChoices } from "../data-block-designer.js";

const TEST_WORDS = { equals: "is", in: "is one of", includes: "includes", not_empty: "is answered" };

const COMMON_PROPS = ["key", "type", "label", "help", "required", "sensitive", "show_if"];

const TYPE_PROPS = {
    text: ["max_length"],
    textarea: ["max_length"],
    number: ["min", "max", "integer"],
    select: ["options"],
    radio: ["options"],
    checklist: ["options"],
    table: ["columns", "min_rows", "max_rows"],
    office: ["filter"],
    branch: ["filter"],
    gathering: ["filter"],
    activity: ["filter"],
};

/** Build an element. `props` sets attributes (data-*, aria-*), properties and text; children are nodes or strings. */
function el(tag, props = {}, ...children) {
    const node = document.createElement(tag);
    for (const [name, value] of Object.entries(props)) {
        if (value === undefined || value === null || value === false) continue;
        if (name === "text") node.textContent = value;
        else if (name === "className") node.className = value;
        else if (name in node && !name.includes("-") && typeof value !== "string") node[name] = value;
        else if (name === "value" || name === "checked" || name === "disabled" || name === "readOnly") node[name] = value;
        else node.setAttribute(name, value === true ? "" : String(value));
    }
    children.flat().forEach((child) => {
        if (child === null || child === undefined || child === false) return;
        node.append(child instanceof Node ? child : document.createTextNode(String(child)));
    });
    return node;
}

let idCounter = 0;
function uid(prefix) {
    idCounter += 1;
    return `${prefix}-${idCounter}`;
}

/**
 * Report form designer (Reports Forms view): edits the draft schema on the Fields and Logic tabs,
 * previews it, saves the draft and publishes it.
 *
 * Every action works by keyboard: reordering uses Move up and Move down buttons, focus follows the
 * moved item, and changes are announced through the status target. Server problems appear in an
 * error summary whose links open the question concerned.
 */
class ReportsFormDesignerController extends Controller {
    static targets = [
        "outline", "properties", "logic", "preview", "errors", "status", "saveButton", "publishSummary",
        "fieldsTab", "logicTab", "previewTab", "versionsTab", "blocksTab", "schedulesTab", "blocks", "blockSample",
        "sampleBranch",
    ];

    static values = {
        schema: Object,
        lockedKeys: Array,
        typeLabels: Object,
        choices: Object,
        editable: Boolean,
        state: String,
        saveUrl: String,
        publishUrl: String,
        previewUrl: String,
        dataSources: Object,
        sampleUrl: String,
    };

    connect() {
        this.schema = JSON.parse(JSON.stringify(this.schemaValue || { sections: [] }));
        if (!Array.isArray(this.schema.sections)) this.schema.sections = [];
        this.selected = this.schema.sections.length ? { section: 0, field: null } : null;
        this.editingRule = null;
        this.dirty = false;
        this.autoKeys = new WeakSet();
        this.publishedColumns = this.initialColumnKeys();
        this.previewSeq = 0;
        this.beforeUnload = (event) => {
            if (!this.dirty) return;
            event.preventDefault();
            event.returnValue = "";
        };
        window.addEventListener("beforeunload", this.beforeUnload);
        this.previewSubmit = (event) => this.checkPreviewAnswers(event);
        if (this.hasPreviewTarget) this.previewTarget.addEventListener("submit", this.previewSubmit);
        this.render();
    }

    disconnect() {
        window.removeEventListener("beforeunload", this.beforeUnload);
        if (this.hasPreviewTarget) this.previewTarget.removeEventListener("submit", this.previewSubmit);
    }

    get locked() {
        return new Set(this.lockedKeysValue || []);
    }

    /** Column keys of published tables as loaded; they stay locked like field keys. */
    initialColumnKeys() {
        const locked = new Set(this.lockedKeysValue || []);
        const columns = {};
        flattenItems(this.schema).forEach((entry) => {
            if (entry.kind === "field" && entry.type === "table" && locked.has(entry.key)) {
                columns[entry.key] = new Set((entry.item.columns || []).map((c) => c.key));
            }
        });
        return columns;
    }

    isColumnLocked(field, column) {
        return Boolean(this.publishedColumns[field.key]?.has(column.key));
    }

    typeLabel(type) {
        if (type === "data_block") return "Data block";
        return (this.typeLabelsValue || {})[type] || type;
    }

    // ----- Rendering -----

    render() {
        this.renderOutline();
        this.renderProperties();
        this.renderLogic();
        this.renderBlocks();
    }

    renderOutline() {
        if (!this.hasOutlineTarget) return;
        const editable = this.editableValue;
        const sections = this.schema.sections;
        const list = el("ol", { className: "list-unstyled reports-outline mb-3" });
        sections.forEach((section, s) => {
            const sectionName = section.title || section.key || `Section ${s + 1}`;
            const isSelected = this.selected?.section === s && this.selected.field === null;
            const item = el("li", { className: "reports-outline-section border rounded p-2 mb-3" },
                this.outlineRow({
                    text: `Section: ${sectionName}`,
                    detail: section.show_if ? "Has a show rule" : null,
                    selected: isSelected,
                    select: { section: s, field: null },
                    name: sectionName,
                    moveAction: "moveSection",
                    canUp: s > 0,
                    canDown: s < sections.length - 1,
                    removeAction: "removeSection",
                    editable,
                    data: { "data-section": s },
                    bold: true,
                }));
            const fields = el("ol", { className: "list-unstyled ms-3 mt-2 mb-2" });
            (section.fields || []).forEach((field, f) => {
                const badges = [this.typeLabel(field.type)];
                if (field.required) badges.push("required");
                if (field.sensitive) badges.push("sensitive");
                if (field.show_if) badges.push("has a show rule");
                const first = s === 0 && f === 0;
                const last = s === sections.length - 1 && f === section.fields.length - 1;
                fields.append(el("li", { className: "mb-1" }, this.outlineRow({
                    text: fieldLabel(field) || field.key,
                    detail: badges.join(", "),
                    selected: this.selected?.section === s && this.selected.field === f,
                    select: { section: s, field: f },
                    name: fieldLabel(field) || field.key,
                    moveAction: "moveField",
                    canUp: !first,
                    canDown: !last,
                    removeAction: "removeField",
                    editable,
                    data: { "data-section": s, "data-field": f },
                })));
            });
            if (!section.fields?.length) {
                fields.append(el("li", { className: "text-body-secondary small", text: "No questions yet." }));
            }
            item.append(fields);
            if (editable) {
                const selectId = uid("reports-add-type");
                const typeSelect = el("select", { className: "form-select form-select-sm", id: selectId, "data-add-type-for": s });
                Object.entries(this.typeLabelsValue || {}).forEach(([type, label]) => {
                    typeSelect.append(el("option", { value: type, text: label }));
                });
                item.append(el("div", { className: "d-flex flex-wrap gap-2 align-items-center ms-3" },
                    el("label", { className: "visually-hidden", for: selectId, text: `Type of question to add to ${sectionName}` }),
                    el("div", { className: "flex-grow-1", style: "max-width: 16rem" }, typeSelect),
                    el("button", {
                        type: "button", className: "btn btn-outline-primary btn-sm",
                        "data-action": "reports-form-designer#addField", "data-section": s,
                    }, "Add question", el("span", { className: "visually-hidden", text: ` to ${sectionName}` })),
                    el("button", {
                        type: "button", className: "btn btn-outline-secondary btn-sm",
                        "data-action": "reports-form-designer#addDataBlock", "data-section": s,
                    }, "Add data block", el("span", { className: "visually-hidden", text: ` to ${sectionName}` })),
                ));
            }
            list.append(item);
        });
        this.outlineTarget.replaceChildren(list);
        if (!sections.length) {
            this.outlineTarget.prepend(el("p", { className: "text-body-secondary", text: "This form has no sections yet." }));
        }
        if (editable) {
            this.outlineTarget.append(el("button", {
                type: "button", className: "btn btn-outline-primary btn-sm",
                "data-action": "reports-form-designer#addSection",
            }, "Add section"));
        }
    }

    outlineRow(options) {
        const data = options.data;
        const select = el("button", {
            type: "button",
            className: `btn btn-link text-start text-decoration-none p-1 flex-grow-1${options.bold ? " fw-semibold" : ""}${options.selected ? " text-primary-emphasis bg-primary-subtle border border-2 border-primary" : ""}`,
            "aria-current": options.selected ? "true" : null,
            "data-action": "reports-form-designer#select",
            "data-role": "select",
            ...data,
        }, el("span", { text: options.text }), options.detail ? [
            el("span", { className: "visually-hidden", text: ", " }),
            el("span", { className: "d-block small text-body-secondary", text: options.detail }),
        ] : null);
        const row = el("div", { className: "d-flex flex-wrap align-items-start gap-1" }, select);
        if (!options.editable) return row;
        const name = el("span", { className: "visually-hidden", text: ` ${options.name}` });
        row.append(
            el("button", {
                type: "button", className: "btn btn-outline-secondary btn-sm", disabled: !options.canUp,
                "data-action": `reports-form-designer#${options.moveAction}`, "data-direction": "-1", "data-role": "up", ...data,
            }, "Move up", name.cloneNode(true)),
            el("button", {
                type: "button", className: "btn btn-outline-secondary btn-sm", disabled: !options.canDown,
                "data-action": `reports-form-designer#${options.moveAction}`, "data-direction": "1", "data-role": "down", ...data,
            }, "Move down", name.cloneNode(true)),
            el("button", {
                type: "button", className: "btn btn-outline-danger btn-sm",
                "data-action": `reports-form-designer#${options.removeAction}`, "data-role": "remove", ...data,
            }, "Remove", name.cloneNode(true)),
        );
        return row;
    }

    renderProperties() {
        if (!this.hasPropertiesTarget) return;
        const item = this.selectedItem();
        if (!item) {
            this.propertiesTarget.replaceChildren(el("p", { className: "text-body-secondary", text: "Choose a section or question to see its properties." }));
            return;
        }
        const panel = el("fieldset", { disabled: !this.editableValue, className: "reports-properties" });
        const legend = this.selected.field === null
            ? "Section properties"
            : (item.type === "data_block" ? "Data block properties" : `${this.typeLabel(item.type)} question properties`);
        panel.append(el("legend", { className: "fs-6 fw-semibold", text: legend }));
        if (this.selected.field === null) {
            panel.append(
                this.textProp("Title", "title", item, { required: true }),
                this.keyProp(item),
                this.textProp("Description", "description", item, { multiline: true, help: "Optional. Shown under the section title." }),
            );
        } else {
            this.fieldProperties(panel, item);
        }
        if (item.show_if) {
            const fields = fieldsByKey(this.schema);
            panel.append(el("p", { className: "mt-3 mb-1" }, el("strong", { text: "Show rule: " }), describeCondition(item.show_if, fields)));
        }
        panel.append(el("button", {
            type: "button", className: "btn btn-link btn-sm px-0", "data-action": "reports-form-designer#openRuleForSelected",
        }, item.show_if ? "Edit the show rule on the Logic tab" : "Add a show rule on the Logic tab"));
        this.propertiesTarget.replaceChildren(panel);
    }

    fieldProperties(panel, field) {
        const type = field.type;
        if (type === "data_block") {
            panel.append(
                this.textProp("Title", "label", field, { help: "Shown above the block. Defaults to what it shows." }),
                this.keyProp(field),
                this.textProp("Help text", "help", field, { multiline: true, help: "Optional. Shown under the title." }),
                ...blockProperties(field, this.blockCatalogue(), el, uid),
            );
            return;
        }
        if (type === "heading" || type === "display_text") {
            panel.append(this.textProp("Text", "text", field, { required: true, multiline: type === "display_text" }), this.keyProp(field));
            return;
        }
        if (type === "attestation") {
            panel.append(
                this.textProp("Statement the filer confirms", "statement", field, { required: true, multiline: true }),
                this.keyProp(field),
                this.textProp("Help text", "help", field, { multiline: true }),
            );
            return;
        }
        panel.append(this.textProp("Label", "label", field, { required: true }), this.keyProp(field), this.typeProp(field));
        panel.append(this.textProp("Help text", "help", field, { multiline: true, help: "Optional. Shown under the question." }));
        panel.append(this.checkProp("Required", "required", field));
        panel.append(this.checkProp("Sensitive", "sensitive", field, "Only people allowed to see sensitive answers can read this answer, for example injury details."));
        if (OPTION_TYPES.includes(type)) panel.append(this.optionsProp(field, "options"));
        if (type === "number") {
            panel.append(
                this.numberProp("Minimum", "min", field),
                this.numberProp("Maximum", "max", field),
                this.checkProp("Whole numbers only", "integer", field),
            );
        }
        if (type === "text" || type === "textarea") panel.append(this.numberProp("Maximum length", "max_length", field, { min: 1, integer: true }));
        if (type === "table") this.tableProperties(panel, field);
        if (type === "office") panel.append(this.choiceListProp("Limit to offices of these departments", field, "department_ids", this.choicesValue.departments || [], true));
        if (type === "branch") panel.append(this.choiceListProp("Limit to branches of these types", field, "branch_types", (this.choicesValue.branch_types || []).map((t) => [t, t]), false));
        if (type === "activity") panel.append(this.choiceListProp("Limit to activities of these groups", field, "activity_group_ids", this.choicesValue.activity_groups || [], true));
        if (type === "gathering") {
            const id = uid("reports-prop");
            const filter = field.filter || {};
            panel.append(el("div", { className: "form-check mb-3" },
                el("input", {
                    type: "checkbox", className: "form-check-input", id, checked: filter.same_branch === true, "data-prop": "filter",
                    "data-action": "change->reports-form-designer#updateSameBranch",
                }),
                el("label", { className: "form-check-label", for: id, text: "Only gatherings of the filing branch" }),
            ));
        }
    }

    tableProperties(panel, field) {
        panel.append(
            this.numberProp("Fewest rows", "min_rows", field, { min: 0, integer: true }),
            this.numberProp("Most rows", "max_rows", field, { min: 0, integer: true, help: "Leave empty for no limit." }),
        );
        const group = el("fieldset", { className: "border rounded p-2 mb-3", "data-prop": "columns" }, el("legend", { className: "fs-6 float-none w-auto px-1", text: "Table columns" }));
        (field.columns || []).forEach((column, c) => {
            const name = column.label || `Column ${c + 1}`;
            const box = el("fieldset", { className: "border-top pt-2 mt-2", "data-column": c },
                el("legend", { className: "fs-6 float-none", text: `Column ${c + 1}: ${name}` }));
            box.append(
                this.textProp("Column label", "label", column, { required: true, column: c }),
                this.textProp("Column key", "key", column, { required: true, column: c, mono: true, readOnly: this.isColumnLocked(field, column), help: this.isColumnLocked(field, column) ? "Locked: published answers use this key." : "Lowercase letters, numbers and underscores." }),
            );
            const typeId = uid("reports-prop");
            const typeSelect = el("select", { className: "form-select form-select-sm", id: typeId, "data-prop": `columns.${c}.type`, "data-column": c, "data-action": "change->reports-form-designer#updateColumnType" });
            TABLE_COLUMN_TYPES.forEach((t) => typeSelect.append(el("option", { value: t, text: this.typeLabel(t), selected: column.type === t })));
            box.append(el("div", { className: "mb-2" }, el("label", { className: "form-label", for: typeId, text: "Column type" }), typeSelect));
            box.append(this.checkProp("Required", "required", column, null, c));
            if (column.type === "select") box.append(this.optionsProp(column, "options", c));
            box.append(el("div", { className: "d-flex flex-wrap gap-1" },
                el("button", { type: "button", className: "btn btn-outline-secondary btn-sm", disabled: c === 0, "data-action": "reports-form-designer#moveColumn", "data-column": c, "data-direction": "-1" }, "Move column up", el("span", { className: "visually-hidden", text: ` ${name}` })),
                el("button", { type: "button", className: "btn btn-outline-secondary btn-sm", disabled: c === field.columns.length - 1, "data-action": "reports-form-designer#moveColumn", "data-column": c, "data-direction": "1" }, "Move column down", el("span", { className: "visually-hidden", text: ` ${name}` })),
                el("button", { type: "button", className: "btn btn-outline-danger btn-sm", disabled: field.columns.length <= 1, "data-action": "reports-form-designer#removeColumn", "data-column": c }, "Remove column", el("span", { className: "visually-hidden", text: ` ${name}` })),
            ));
            group.append(box);
        });
        group.append(el("button", { type: "button", className: "btn btn-outline-primary btn-sm mt-2", "data-action": "reports-form-designer#addColumn" }, "Add column"));
        panel.append(group);
    }

    textProp(label, prop, target, options = {}) {
        const id = uid("reports-prop");
        const helpId = options.help ? `${id}-help` : null;
        const attrs = {
            className: `form-control form-control-sm${options.mono ? " font-monospace" : ""}`,
            id,
            value: target[prop] ?? "",
            "data-prop": options.column !== undefined ? `columns.${options.column}.${prop}` : prop,
            "data-name": prop,
            "data-column": options.column,
            "aria-describedby": helpId,
            "aria-required": options.required ? "true" : null,
            readOnly: options.readOnly || false,
            "data-action": "input->reports-form-designer#updateText",
        };
        const input = options.multiline ? el("textarea", { ...attrs, rows: 3 }) : el("input", { ...attrs, type: "text" });
        if (options.multiline) input.value = target[prop] ?? "";
        return el("div", { className: "mb-3" },
            el("label", { className: "form-label", for: id }, label, options.required ? el("span", { className: "text-body-secondary", text: " (required)" }) : null),
            input,
            helpId ? el("div", { className: "form-text", id: helpId, text: options.help }) : null);
    }

    keyProp(item) {
        const locked = this.locked.has(item.key);
        return this.textProp("Key", "key", item, {
            required: true,
            mono: true,
            readOnly: locked,
            help: locked
                ? "Locked: this key has been published and answers are stored under it."
                : "Lowercase letters, numbers and underscores. Generated from the label until you change it; locked after the first publish.",
        });
    }

    typeProp(field) {
        const id = uid("reports-prop");
        const locked = this.locked.has(field.key);
        const select = el("select", {
            className: "form-select form-select-sm", id, disabled: locked, "data-prop": "type",
            "aria-describedby": locked ? `${id}-help` : null, "data-action": "change->reports-form-designer#updateType",
        });
        Object.entries(this.typeLabelsValue || {}).forEach(([type, label]) => {
            if (["heading", "display_text", "attestation"].includes(type) && type !== field.type) return;
            select.append(el("option", { value: type, text: label, selected: type === field.type }));
        });
        return el("div", { className: "mb-3" },
            el("label", { className: "form-label", for: id, text: "Question type" }),
            select,
            locked ? el("div", { className: "form-text", id: `${id}-help`, text: "Published questions keep their type. Add a new question instead." }) : null);
    }

    checkProp(label, prop, target, help = null, column = undefined) {
        const id = uid("reports-prop");
        return el("div", { className: "form-check mb-3" },
            el("input", {
                type: "checkbox", className: "form-check-input", id, checked: target[prop] === true,
                "data-prop": column !== undefined ? `columns.${column}.${prop}` : prop, "data-name": prop, "data-column": column,
                "aria-describedby": help ? `${id}-help` : null,
                "data-action": "change->reports-form-designer#updateCheck",
            }),
            el("label", { className: "form-check-label", for: id, text: label }),
            help ? el("div", { className: "form-text", id: `${id}-help`, text: help }) : null);
    }

    numberProp(label, prop, target, options = {}) {
        const id = uid("reports-prop");
        return el("div", { className: "mb-3" },
            el("label", { className: "form-label", for: id, text: label }),
            el("input", {
                type: "number", className: "form-control form-control-sm", id, value: target[prop] ?? "",
                min: options.min, step: options.integer ? "1" : "any", "data-prop": prop, "data-name": prop,
                "data-integer": options.integer ? "true" : null, "aria-describedby": options.help ? `${id}-help` : null,
                "data-action": "input->reports-form-designer#updateNumber",
            }),
            options.help ? el("div", { className: "form-text", id: `${id}-help`, text: options.help }) : null);
    }

    optionsProp(target, prop, column = undefined) {
        const id = uid("reports-prop");
        const textarea = el("textarea", {
            className: "form-control form-control-sm", id, rows: 4, "aria-describedby": `${id}-help`,
            "data-prop": column !== undefined ? `columns.${column}.${prop}` : prop, "data-column": column,
            "data-action": "input->reports-form-designer#updateOptions",
        });
        textarea.value = (target[prop] || []).join("\n");
        return el("div", { className: "mb-3" },
            el("label", { className: "form-label", for: id }, "Options", el("span", { className: "text-body-secondary", text: " (required)" })),
            textarea,
            el("div", { className: "form-text", id: `${id}-help`, text: "One option per line." }));
    }

    /** The data source catalogue with this form's own questions as choices for the previous-report block. */
    blockCatalogue() {
        const catalogue = this.dataSourcesValue || {};
        return { ...catalogue, choices: { ...(catalogue.choices || {}), form_fields: questionChoices(this.schema) } };
    }

    choiceListProp(legend, field, filterKey, choices, numeric) {
        const selected = new Set((field.filter || {})[filterKey] || []);
        const group = el("fieldset", { className: "mb-3", "data-prop": "filter" }, el("legend", { className: "fs-6", text: legend }));
        if (!choices.length) group.append(el("p", { className: "small text-body-secondary", text: "There is nothing to choose from yet." }));
        choices.forEach(([value, label]) => {
            const id = uid("reports-prop");
            group.append(el("div", { className: "form-check" },
                el("input", {
                    type: "checkbox", className: "form-check-input", id, value: String(value), checked: selected.has(value),
                    "data-filter-key": filterKey, "data-numeric": numeric ? "true" : "false",
                    "data-action": "change->reports-form-designer#updateFilterList",
                }),
                el("label", { className: "form-check-label", for: id, text: label })));
        });
        group.append(el("div", { className: "form-text", text: "Leave all unticked to allow every choice." }));
        return group;
    }

    renderLogic() {
        if (!this.hasLogicTarget) return;
        const fields = fieldsByKey(this.schema);
        const problems = ruleProblems(this.schema);
        const list = el("ol", { className: "list-group mb-3" });
        flattenItems(this.schema).forEach((entry) => {
            const isSection = entry.kind === "section";
            const position = { section: entry.section, field: isSection ? null : entry.field };
            const editing = this.editingRule && this.editingRule.section === position.section && this.editingRule.field === position.field;
            const rule = entry.item.show_if;
            const text = rule ? describeRule(entry.label, rule, fields) : "Always shown.";
            const row = el("li", { className: `list-group-item${isSection ? " list-group-item-light" : ""}` });
            const header = el("div", { className: "d-flex flex-wrap justify-content-between gap-2" },
                el("div", {},
                    el("span", { className: "fw-semibold", text: isSection ? `Section: ${entry.label}` : entry.label }),
                    isSection ? null : el("span", { className: "small text-body-secondary", text: ` (${this.typeLabel(entry.type)})` }),
                    el("p", { className: "mb-0 small", text }),
                    ...(problems[entry.key] || []).map((message) => el("p", { className: "mb-0 small text-danger" }, el("strong", { text: "Problem: " }), message))),
                this.editableValue && !editing ? el("button", {
                    type: "button", className: "btn btn-primary btn-sm align-self-start",
                    "data-action": "reports-form-designer#editRule", "data-section": entry.section,
                    "data-field": isSection ? null : entry.field,
                }, rule ? "Edit rule" : "Add rule", el("span", { className: "visually-hidden", text: ` for ${entry.label}` })) : null);
            row.append(header);
            if (editing) row.append(this.ruleEditor(entry));
            list.append(row);
        });
        this.logicTarget.replaceChildren(list);
    }

    ruleEditor(entry) {
        const position = this.editingRule;
        const owner = entry.item;
        const candidates = earlierInputFields(this.schema, position.section, position.field);
        const box = el("fieldset", { className: "border rounded p-3 mt-2", "data-rule-editor": "true" },
            el("legend", { className: "fs-6 float-none w-auto px-1", text: `Rule for ${entry.label}` }));
        if (!candidates.length) {
            box.append(el("p", { text: "Rules can only use questions that come earlier. Add a question above this one first." }));
            box.append(el("button", { type: "button", className: "btn btn-outline-secondary btn-sm", "data-action": "reports-form-designer#closeRule" }, "Close"));
            return box;
        }
        const parsed = this.parseRule(owner.show_if);
        const modeId = uid("reports-rule");
        const mode = el("select", { className: "form-select form-select-sm", id: modeId, "data-action": "change->reports-form-designer#updateRuleMode", "data-rule-mode": "true" },
            el("option", { value: "all", text: "all of these are true", selected: parsed.mode === "all" }),
            el("option", { value: "any", text: "any of these is true", selected: parsed.mode === "any" }));
        box.append(el("div", { className: "mb-3", style: "max-width: 20rem" }, el("label", { className: "form-label", for: modeId, text: "Show when" }), mode));
        const candidateMap = Object.fromEntries(candidates.map((f) => [f.key, f]));
        parsed.conditions.forEach((condition, i) => box.append(this.conditionRow(condition, i, candidates, candidateMap)));
        if (!parsed.conditions.length) box.append(el("p", { className: "small text-body-secondary", text: "No conditions yet: the question is always shown." }));
        box.append(el("div", { className: "d-flex flex-wrap gap-2 mt-2" },
            el("button", { type: "button", className: "btn btn-outline-primary btn-sm", "data-action": "reports-form-designer#addCondition" }, "Add condition"),
            el("button", { type: "button", className: "btn btn-primary btn-sm", "data-action": "reports-form-designer#closeRule" }, "Done"),
            owner.show_if ? el("button", { type: "button", className: "btn btn-outline-danger btn-sm", "data-action": "reports-form-designer#removeRule" }, "Remove rule") : null));
        return box;
    }

    conditionRow(condition, index, candidates, candidateMap) {
        const row = el("fieldset", { className: "border-top pt-2 mt-2", "data-condition": index },
            el("legend", { className: "fs-6 float-none", text: `Condition ${index + 1}` }));
        if (condition.all || condition.any) {
            row.append(el("p", { className: "small mb-1", text: `A group: ${describeCondition(condition, fieldsByKey(this.schema))}. Groups inside groups can be removed here but not edited.` }));
            row.append(el("button", { type: "button", className: "btn btn-outline-danger btn-sm", "data-action": "reports-form-designer#removeCondition", "data-condition": index }, "Remove condition", el("span", { className: "visually-hidden", text: ` ${index + 1}` })));
            return row;
        }
        const target = candidateMap[condition.field];
        const grid = el("div", { className: "row g-2 align-items-end" });
        const fieldId = uid("reports-rule");
        const fieldSelect = el("select", { className: "form-select form-select-sm", id: fieldId, "data-condition": index, "data-part": "field", "data-action": "change->reports-form-designer#updateCondition" });
        if (!target) fieldSelect.append(el("option", { value: "", text: condition.field ? `${condition.field} (not available)` : "Choose a question", selected: true }));
        candidates.forEach((f) => fieldSelect.append(el("option", { value: f.key, text: fieldLabel(f), selected: f.key === condition.field })));
        grid.append(el("div", { className: "col-md-5" }, el("label", { className: "form-label small", for: fieldId, text: "Question" }), fieldSelect));
        const tests = target ? testsForType(target.type) : [];
        const operator = Object.keys(condition).find((k) => k !== "field");
        const testId = uid("reports-rule");
        const testSelect = el("select", { className: "form-select form-select-sm", id: testId, disabled: !target, "data-condition": index, "data-part": "test", "data-action": "change->reports-form-designer#updateCondition" });
        tests.forEach((t) => testSelect.append(el("option", { value: t, text: TEST_WORDS[t], selected: t === operator })));
        grid.append(el("div", { className: "col-md-3" }, el("label", { className: "form-label small", for: testId, text: "Test" }), testSelect));
        if (target && operator && operator !== "not_empty") grid.append(el("div", { className: "col-md-4" }, this.conditionValue(condition, operator, target, index)));
        row.append(grid);
        row.append(el("button", { type: "button", className: "btn btn-outline-danger btn-sm mt-2", "data-action": "reports-form-designer#removeCondition", "data-condition": index }, "Remove condition", el("span", { className: "visually-hidden", text: ` ${index + 1}` })));
        return row;
    }

    conditionValue(condition, operator, target, index) {
        const id = uid("reports-rule");
        const value = condition[operator];
        const common = { id, "data-condition": index, "data-part": "value", "data-action": "change->reports-form-designer#updateCondition" };
        if (operator === "in") {
            const group = el("fieldset", { "data-condition": index }, el("legend", { className: "form-label small", text: "Values" }));
            (target.options || []).forEach((option) => {
                const optionId = uid("reports-rule");
                group.append(el("div", { className: "form-check" },
                    el("input", { type: "checkbox", className: "form-check-input", id: optionId, value: option, checked: (value || []).includes(option), "data-condition": index, "data-part": "in", "data-action": "change->reports-form-designer#updateCondition" }),
                    el("label", { className: "form-check-label", for: optionId, text: option })));
            });
            return group;
        }
        let control;
        if (target.type === "yes_no") {
            control = el("select", { className: "form-select form-select-sm", ...common },
                el("option", { value: "true", text: "Yes", selected: value === true }),
                el("option", { value: "false", text: "No", selected: value === false }));
        } else if (OPTION_TYPES.includes(target.type)) {
            control = el("select", { className: "form-select form-select-sm", ...common });
            (target.options || []).forEach((option) => control.append(el("option", { value: option, text: option, selected: option === value })));
        } else {
            const inputType = target.type === "number" ? "number" : target.type === "date" ? "date" : "text";
            control = el("input", { className: "form-control form-control-sm", type: inputType, value: value ?? "", ...common, "data-action": "input->reports-form-designer#updateCondition" });
        }
        return el("div", {}, el("label", { className: "form-label small", for: id, text: "Value" }), control);
    }

    // ----- Selection and structure -----

    selectedItem() {
        if (!this.selected) return null;
        const section = this.schema.sections[this.selected.section];
        if (!section) return null;
        return this.selected.field === null ? section : section.fields?.[this.selected.field] ?? null;
    }

    positionFrom(element) {
        const section = Number(element.dataset.section);
        const field = element.dataset.field === undefined || element.dataset.field === "" ? null : Number(element.dataset.field);
        return { section, field };
    }

    select(event) {
        this.selected = this.positionFrom(event.currentTarget);
        this.renderOutline();
        this.renderProperties();
        const item = this.selectedItem();
        const name = this.selected.field === null ? item?.title : fieldLabel(item);
        this.setStatus(`Editing ${name}.${this.dirty ? " Unsaved changes." : ""}`);
        this.focusOutline(this.selected, "select");
        this.focusFirstProperty();
    }

    addSection() {
        const title = `Section ${this.schema.sections.length + 1}`;
        this.schema.sections.push({ key: keyFromLabel(title, allKeys(this.schema)), title, fields: [] });
        this.selected = { section: this.schema.sections.length - 1, field: null };
        this.autoKeys.add(this.schema.sections[this.selected.section]);
        this.changed(`Added ${title}.`, { properties: true });
        this.focusProperty("title");
    }

    addField(event) {
        const s = Number(event.currentTarget.dataset.section);
        const select = this.outlineTarget.querySelector(`[data-add-type-for="${s}"]`);
        const type = select?.value || "text";
        const field = newField(type, allKeys(this.schema), this.typeLabel(type));
        this.schema.sections[s].fields.push(field);
        this.autoKeys.add(field);
        (field.columns || []).forEach((column) => this.autoKeys.add(column));
        this.selected = { section: s, field: this.schema.sections[s].fields.length - 1 };
        this.changed(`Added a ${this.typeLabel(type)} question to ${this.schema.sections[s].title}.`, { properties: true });
        this.focusFirstProperty();
    }

    addDataBlock(event) {
        const s = Number(event.currentTarget.dataset.section);
        const catalogue = this.dataSourcesValue || {};
        const sourceKey = Object.keys(catalogue.sources || {})[0] || "core.report_context";
        const label = catalogue.sources?.[sourceKey]?.label || "Data block";
        const field = newDataBlock(sourceKey, catalogue, keyFromLabel(label, allKeys(this.schema)));
        this.schema.sections[s].fields.push(field);
        this.autoKeys.add(field);
        this.selected = { section: s, field: this.schema.sections[s].fields.length - 1 };
        this.changed(`Added a data block to ${this.schema.sections[s].title}.`, { properties: true });
        this.focusFirstProperty();
    }

    updateBlock(event) {
        const field = this.selectedItem();
        if (!field || field.type !== "data_block") return;
        const input = event.currentTarget;
        const { rerender } = applyBlockEdit(field, input, this.dataSourcesValue || {}, this.propertiesTarget);
        if (input.dataset.blockProp === "source" && this.autoKeys.has(field)) {
            field.key = keyFromLabel(field.label, allKeys(this.schema).filter((k) => k !== field.key));
        }
        this.changed(null, { properties: Boolean(rerender), outline: input.dataset.blockProp === "source" });
        if (rerender) {
            const selector = `[data-block-prop="${input.dataset.blockProp}"]`;
            this.propertiesTarget.querySelector(selector)?.focus();
        }
    }

    /** The Data blocks tab: blocks placed on the form and what each shows. */
    renderBlocks() {
        if (!this.hasBlocksTarget) return;
        const catalogue = this.dataSourcesValue || {};
        const placed = flattenItems(this.schema).filter((entry) => entry.kind === "field" && entry.type === "data_block");
        if (!placed.length) {
            this.blocksTarget.replaceChildren(el("p", {
                text: "This form has no data blocks yet. Add one to a section on the Fields tab with Add data block.",
            }));
            return;
        }
        const list = el("ul", { className: "list-group mb-3" });
        placed.forEach((entry) => {
            const source = catalogue.sources?.[entry.item.source];
            const section = this.schema.sections[entry.section];
            list.append(el("li", { className: "list-group-item d-flex flex-wrap justify-content-between gap-2" },
                el("span", {},
                    el("strong", { text: entry.label || entry.key }),
                    ` · ${source ? source.label : "Unknown source"} · in ${section.title || section.key}`,
                    source && !source.available ? el("span", { className: "badge text-bg-warning ms-2", text: "Not available in this kingdom" }) : null),
                el("button", {
                    type: "button", className: "btn btn-link btn-sm p-0", "data-section": entry.section, "data-field": entry.field,
                    "data-action": "reports-form-designer#editBlock",
                }, "Edit", el("span", { className: "visually-hidden", text: ` ${entry.label || entry.key}` }))));
        });
        this.blocksTarget.replaceChildren(list);
    }

    editBlock(event) {
        this.selected = { section: Number(event.currentTarget.dataset.section), field: Number(event.currentTarget.dataset.field) };
        this.showTab("fields");
        this.renderOutline();
        this.renderProperties();
        this.focusFirstProperty();
    }

    async loadBlockSample() {
        if (!this.hasBlockSampleTarget || !this.sampleUrlValue) return;
        const branchId = this.hasSampleBranchTarget ? this.sampleBranchTarget.value : "";
        if (!branchId) {
            this.blockSampleTarget.replaceChildren(el("p", { className: "text-body-secondary", text: "Choose a branch to see a sample." }));
            return;
        }
        this.blockSampleTarget.setAttribute("aria-busy", "true");
        try {
            const response = await fetch(this.sampleUrlValue, {
                method: "POST",
                headers: { "Content-Type": "application/json", Accept: "text/html", "X-Requested-With": "XMLHttpRequest", "X-CSRF-Token": this.csrfToken() },
                body: JSON.stringify({ schema: this.schema, branch_id: Number(branchId) }),
            });
            if (!response.ok) throw new Error(String(response.status));
            this.blockSampleTarget.innerHTML = await response.text();
            this.setStatus("Sample updated.");
        } catch {
            this.blockSampleTarget.replaceChildren(el("p", { className: "text-danger", text: "The sample could not be loaded. Fix any problems in the form and try again." }));
        } finally {
            this.blockSampleTarget.setAttribute("aria-busy", "false");
        }
    }

    moveSection(event) {
        const { section } = this.positionFrom(event.currentTarget);
        const direction = Number(event.currentTarget.dataset.direction);
        const target = moveInList(this.schema.sections, section, direction);
        if (target === null) return;
        this.selected = { section: target, field: null };
        const name = this.schema.sections[target].title;
        this.changed(`${name} moved ${direction < 0 ? "up" : "down"}, now section ${target + 1} of ${this.schema.sections.length}.`, { properties: true });
        this.focusOutline(this.selected, direction < 0 ? "up" : "down");
    }

    moveField(event) {
        const { section, field } = this.positionFrom(event.currentTarget);
        const direction = Number(event.currentTarget.dataset.direction);
        const name = fieldLabel(this.schema.sections[section].fields[field]);
        const moved = moveField(this.schema, section, field, direction);
        if (!moved) return;
        this.selected = moved;
        const host = this.schema.sections[moved.section];
        this.changed(`${name} moved ${direction < 0 ? "up" : "down"}, now question ${moved.field + 1} of ${host.fields.length} in ${host.title}.`, { properties: true });
        this.focusOutline(moved, direction < 0 ? "up" : "down");
    }

    async removeSection(event) {
        const { section } = this.positionFrom(event.currentTarget);
        const target = this.schema.sections[section];
        const count = target.fields?.length || 0;
        const ok = await this.confirm(count
            ? `Remove the section ${target.title} and its ${count} question${count === 1 ? "" : "s"}? Rules that use them will need fixing.`
            : `Remove the section ${target.title}?`);
        if (!ok) return;
        this.schema.sections.splice(section, 1);
        this.selected = this.schema.sections.length ? { section: Math.min(section, this.schema.sections.length - 1), field: null } : null;
        this.changed(`Removed ${target.title}.`, { properties: true });
        if (this.selected) this.focusOutline(this.selected, "select");
        else this.outlineTarget.querySelector('[data-action="reports-form-designer#addSection"]')?.focus();
    }

    async removeField(event) {
        const { section, field } = this.positionFrom(event.currentTarget);
        const fields = this.schema.sections[section].fields;
        const target = fields[field];
        const usedBy = this.rulesUsing(target.key);
        const ok = await this.confirm(usedBy.length
            ? `Remove ${fieldLabel(target)}? ${usedBy.length} rule${usedBy.length === 1 ? " uses" : "s use"} it and will need fixing.`
            : `Remove ${fieldLabel(target)}?`);
        if (!ok) return;
        fields.splice(field, 1);
        this.selected = fields.length ? { section, field: Math.min(field, fields.length - 1) } : { section, field: null };
        this.changed(`Removed ${fieldLabel(target)}.`, { properties: true });
        this.focusOutline(this.selected, "select");
    }

    rulesUsing(key) {
        return flattenItems(this.schema).filter((entry) => JSON.stringify(entry.item.show_if || null).includes(`"field":${JSON.stringify(key)}`));
    }

    // ----- Property updates -----

    targetFor(element) {
        const item = this.selectedItem();
        if (element.dataset.column !== undefined && element.dataset.column !== "") {
            return item.columns[Number(element.dataset.column)];
        }
        return item;
    }

    updateText(event) {
        const input = event.currentTarget;
        const target = this.targetFor(input);
        const item = this.selectedItem();
        const prop = input.dataset.name;
        const isNameProp = ["label", "title", "text", "statement"].includes(prop);
        if (prop === "key") {
            target.key = input.value.trim();
            this.autoKeys.delete(target);
            const invalid = !isValidKey(target.key);
            input.classList.toggle("is-invalid", invalid);
            if (invalid) input.setAttribute("aria-invalid", "true");
            else input.removeAttribute("aria-invalid");
        } else {
            if (input.value === "" && !isNameProp) delete target[prop];
            else target[prop] = input.value;
            if (isNameProp && this.autoKeys.has(target)) this.regenerateKey(target, item, input);
        }
        this.changed(null);
    }

    /** Keep a new item's key in step with its label until the designer edits the key. */
    regenerateKey(target, item, input) {
        const isColumn = target !== item;
        const others = isColumn
            ? (item.columns || []).filter((c) => c !== target).map((c) => c.key)
            : allKeys(this.schema).filter((k) => k !== target.key);
        target.key = keyFromLabel(input.value, others);
        const selector = isColumn ? `[data-prop="columns.${input.dataset.column}.key"]` : '[data-prop="key"]';
        const keyInput = this.propertiesTarget.querySelector(selector);
        if (keyInput) keyInput.value = target.key;
    }

    updateCheck(event) {
        const input = event.currentTarget;
        const target = this.targetFor(input);
        if (input.checked) target[input.dataset.name] = true;
        else delete target[input.dataset.name];
        this.changed(null);
    }

    updateNumber(event) {
        const input = event.currentTarget;
        const item = this.selectedItem();
        const raw = input.value.trim();
        if (raw === "" || Number.isNaN(Number(raw))) delete item[input.dataset.name];
        else item[input.dataset.name] = input.dataset.integer === "true" ? Math.trunc(Number(raw)) : Number(raw);
        this.changed(null, { outline: false });
    }

    updateOptions(event) {
        const input = event.currentTarget;
        const target = this.targetFor(input);
        target.options = input.value.split("\n").map((o) => o.trim()).filter((o) => o !== "");
        this.changed(null, { outline: false });
    }

    updateType(event) {
        const field = this.selectedItem();
        const type = event.currentTarget.value;
        const keep = new Set([...COMMON_PROPS, ...(TYPE_PROPS[type] || [])]);
        Object.keys(field).forEach((prop) => {
            if (!keep.has(prop)) delete field[prop];
        });
        field.type = type;
        if (OPTION_TYPES.includes(type) && !field.options?.length) field.options = ["Option 1", "Option 2"];
        if (type === "table" && !field.columns?.length) {
            field.columns = [{ key: "column_1", label: "Column 1", type: "text" }];
            this.autoKeys.add(field.columns[0]);
        }
        this.changed(`Changed to a ${this.typeLabel(type)} question.`, { properties: true });
        this.focusProperty("type");
    }

    updateColumnType(event) {
        const field = this.selectedItem();
        const c = Number(event.currentTarget.dataset.column);
        const column = field.columns[c];
        column.type = event.currentTarget.value;
        if (column.type === "select" && !column.options?.length) column.options = ["Option 1", "Option 2"];
        if (column.type !== "select") delete column.options;
        this.changed(null, { properties: true });
        this.focusProperty(`columns.${c}.type`);
    }

    updateFilterList(event) {
        const field = this.selectedItem();
        const key = event.currentTarget.dataset.filterKey;
        const numeric = event.currentTarget.dataset.numeric === "true";
        const values = [...this.propertiesTarget.querySelectorAll(`[data-filter-key="${key}"]:checked`)]
            .map((input) => (numeric ? Number(input.value) : input.value));
        field.filter = { ...(field.filter || {}) };
        if (values.length) field.filter[key] = values;
        else delete field.filter[key];
        if (!Object.keys(field.filter).length) delete field.filter;
        this.changed(null, { outline: false });
    }

    updateSameBranch(event) {
        const field = this.selectedItem();
        if (event.currentTarget.checked) field.filter = { same_branch: true };
        else delete field.filter;
        this.changed(null, { outline: false });
    }

    addColumn() {
        const field = this.selectedItem();
        field.columns = field.columns || [];
        const n = field.columns.length + 1;
        const keys = field.columns.map((c) => c.key);
        const column = { key: keyFromLabel(`Column ${n}`, keys), label: `Column ${n}`, type: "text" };
        field.columns.push(column);
        this.autoKeys.add(column);
        this.changed(`Added column ${n}.`, { properties: true });
        this.focusProperty(`columns.${n - 1}.label`);
    }

    moveColumn(event) {
        const field = this.selectedItem();
        const c = Number(event.currentTarget.dataset.column);
        const direction = Number(event.currentTarget.dataset.direction);
        const target = moveInList(field.columns, c, direction);
        if (target === null) return;
        this.changed(`Column moved ${direction < 0 ? "up" : "down"}, now column ${target + 1} of ${field.columns.length}.`, { properties: true });
        const buttons = this.propertiesTarget.querySelectorAll(`[data-action="reports-form-designer#moveColumn"][data-column="${target}"]`);
        const preferred = [...buttons].find((b) => b.dataset.direction === String(direction) && !b.disabled) || [...buttons].find((b) => !b.disabled);
        preferred?.focus();
    }

    removeColumn(event) {
        const field = this.selectedItem();
        const c = Number(event.currentTarget.dataset.column);
        if (field.columns.length <= 1) return;
        const [removed] = field.columns.splice(c, 1);
        this.changed(`Removed column ${removed.label || c + 1}.`, { properties: true });
        this.focusProperty(`columns.${Math.min(c, field.columns.length - 1)}.label`);
    }

    // ----- Logic -----

    openRuleForSelected() {
        if (!this.selected) return;
        this.editingRule = { ...this.selected };
        this.showTab("logic");
        this.renderLogic();
        this.focusRuleEditor();
    }

    editRule(event) {
        this.editingRule = this.positionFrom(event.currentTarget);
        this.renderLogic();
        this.focusRuleEditor();
    }

    closeRule() {
        const position = this.editingRule;
        this.editingRule = null;
        this.renderLogic();
        if (position) {
            const selector = `[data-action="reports-form-designer#editRule"][data-section="${position.section}"]${position.field === null ? ":not([data-field])" : `[data-field="${position.field}"]`}`;
            this.logicTarget.querySelector(selector)?.focus();
        }
    }

    removeRule() {
        const item = this.ruleOwner();
        delete item.show_if;
        this.changed("Rule removed.", { logic: false });
        this.closeRule();
    }

    ruleOwner() {
        const { section, field } = this.editingRule;
        const host = this.schema.sections[section];
        return field === null ? host : host.fields[field];
    }

    parseRule(rule) {
        if (!rule) return { mode: "all", conditions: [] };
        if (Array.isArray(rule.all)) return { mode: "all", conditions: [...rule.all] };
        if (Array.isArray(rule.any)) return { mode: "any", conditions: [...rule.any] };
        return { mode: "all", conditions: [rule] };
    }

    storeRule(parsed) {
        const item = this.ruleOwner();
        if (!parsed.conditions.length) delete item.show_if;
        else if (parsed.conditions.length === 1) item.show_if = parsed.conditions[0];
        else item.show_if = { [parsed.mode]: parsed.conditions };
    }

    addCondition() {
        const parsed = this.parseRule(this.ruleOwner().show_if);
        const { section, field } = this.editingRule;
        const candidates = earlierInputFields(this.schema, section, field);
        const target = candidates[candidates.length - 1];
        parsed.conditions.push(this.defaultCondition(target));
        this.storeRule(parsed);
        this.changed(`Condition ${parsed.conditions.length} added.`, { logic: true });
        this.logicTarget.querySelector(`[data-condition="${parsed.conditions.length - 1}"][data-part="field"]`)?.focus();
    }

    defaultCondition(target) {
        const test = testsForType(target.type)[0];
        const condition = { field: target.key };
        if (test === "not_empty") condition.not_empty = true;
        else if (test === "equals") condition.equals = target.type === "yes_no" ? true : OPTION_TYPES.includes(target.type) ? target.options?.[0] ?? "" : target.type === "number" ? 0 : "";
        else if (test === "includes") condition.includes = target.options?.[0] ?? "";
        else if (test === "in") condition.in = target.options?.length ? [target.options[0]] : [];
        return condition;
    }

    removeCondition(event) {
        const parsed = this.parseRule(this.ruleOwner().show_if);
        const index = Number(event.currentTarget.dataset.condition);
        parsed.conditions.splice(index, 1);
        this.storeRule(parsed);
        this.changed(`Condition ${index + 1} removed.`, { logic: true });
        this.logicTarget.querySelector('[data-action="reports-form-designer#addCondition"]')?.focus();
    }

    updateRuleMode(event) {
        const parsed = this.parseRule(this.ruleOwner().show_if);
        parsed.mode = event.currentTarget.value;
        this.storeRule(parsed);
        this.changed(null, { logic: true });
        this.logicTarget.querySelector("[data-rule-mode]")?.focus();
    }

    updateCondition(event) {
        const input = event.currentTarget;
        const index = Number(input.dataset.condition);
        const part = input.dataset.part;
        const parsed = this.parseRule(this.ruleOwner().show_if);
        const { section, field } = this.editingRule;
        const candidates = Object.fromEntries(earlierInputFields(this.schema, section, field).map((f) => [f.key, f]));
        let condition = parsed.conditions[index];
        if (part === "field") {
            condition = this.defaultCondition(candidates[input.value]);
        } else if (part === "test") {
            const target = candidates[condition.field];
            const fresh = this.defaultCondition(target);
            condition = { field: condition.field };
            if (input.value === "not_empty") condition.not_empty = true;
            else if (input.value === "equals") condition.equals = fresh.equals ?? (target.type === "yes_no" ? true : target.options?.[0] ?? "");
            else if (input.value === "in") condition.in = target.options?.length ? [target.options[0]] : [];
            else if (input.value === "includes") condition.includes = target.options?.[0] ?? "";
        } else if (part === "value") {
            const target = candidates[condition.field];
            const operator = Object.keys(condition).find((k) => k !== "field");
            let value = input.value;
            if (target.type === "yes_no") value = value === "true";
            else if (target.type === "number") value = value === "" ? 0 : Number(value);
            condition = { field: condition.field, [operator]: value };
        } else if (part === "in") {
            const boxes = this.logicTarget.querySelectorAll(`[data-condition="${index}"][data-part="in"]`);
            condition = { field: condition.field, in: [...boxes].filter((b) => b.checked).map((b) => b.value) };
        }
        parsed.conditions[index] = condition;
        this.storeRule(parsed);
        const keepText = part === "value" && input.tagName === "INPUT" && input.type !== "checkbox";
        if (keepText) {
            this.changed(null, { logic: false });
            return;
        }
        this.changed(null, { logic: true });
        const controls = [...this.logicTarget.querySelectorAll(`[data-condition="${index}"][data-part="${part}"]`)];
        (part === "in" ? controls.find((c) => c.value === input.value) : controls[0])?.focus();
    }

    focusRuleEditor() {
        const editor = this.logicTarget.querySelector("[data-rule-editor]");
        editor?.querySelector("select, input, button")?.focus();
    }

    // ----- Change tracking, saving and publishing -----

    /**
     * Mark the draft changed, announce `message`, and re-render what depends on the change. The
     * Logic list re-renders unless focus is inside it, so rule text stays current.
     */
    changed(message, { outline = true, properties = false, logic = "auto" } = {}) {
        this.dirty = true;
        this.setStatus(message ? `${message} Unsaved changes.` : "Unsaved changes.");
        if (outline) {
            this.renderOutline();
            this.renderBlocks();
        }
        if (properties) this.renderProperties();
        if (logic === true || (logic === "auto" && !this.logicTarget?.contains(document.activeElement))) this.renderLogic();
    }

    setStatus(message) {
        if (this.hasStatusTarget) this.statusTarget.textContent = message;
    }

    csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
    }

    async post(url, body) {
        const response = await fetch(url, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
                "X-CSRF-Token": this.csrfToken(),
            },
            body: JSON.stringify(body),
        });
        let data = {};
        try {
            data = await response.json();
        } catch {
            data = {};
        }
        return { ok: response.ok, status: response.status, data };
    }

    /** The request body with the version state this page was opened with, so a stale save is refused. */
    withState(body) {
        return this.stateValue ? { ...body, state: this.stateValue } : body;
    }

    /** Keep the version state the server sends back after it saved something. */
    rememberState(data) {
        if (typeof data?.state !== "string" || data.state === "") return;
        this.stateValue = data.state;
        // Only a successful save advances the discard and delete confirmations on this page.
        this.element.querySelectorAll('#nav-versions input[name="state"]').forEach(input => {
            input.value = data.state;
        });
    }

    async save() {
        if (!this.editableValue) return;
        this.busy(true);
        let again = false;
        try {
            const { ok, status, data } = await this.post(this.saveUrlValue, this.withState({ schema: this.schema }));
            if (ok) {
                this.dirty = false;
                this.rememberState(data);
                this.clearErrors();
                this.setStatus(data.message || "Draft saved.");
            } else if (status === 409) {
                again = await this.saveOverConflict(data);
            } else if (status === 422 && Array.isArray(data.errors)) {
                this.showErrors("The draft could not be saved", data.errors);
            } else {
                await this.alert("The draft could not be saved. Check your connection and try again.");
            }
        } catch {
            await this.alert("The draft could not be saved. Check your connection and try again.");
        } finally {
            this.busy(false);
        }
        if (again) await this.save();
    }

    /**
     * Someone else saved or published the form since this page was opened, so the server saved nothing.
     * The work stays on the page; the designer chooses whether to save it as the draft anyway.
     */
    async saveOverConflict(data) {
        this.setStatus("Not saved: someone else changed this form after you opened it.");
        if (typeof data?.state !== "string" || data.state === "") {
            await this.alert("Someone else changed this form after you opened it, so your draft was not saved. Reload the page to see the form as it is now.");
            return false;
        }
        const confirmed = await this.confirm(
            `${data.message || "Someone else changed this form after you opened it."} `
            + "Your work is still on this page. Save it as the draft anyway? That replaces a draft they saved; "
            + "if they published, yours becomes the next draft and the published version stays as it is. "
            + "Cancel to keep working without saving. To see their version instead, reload the page.",
        );
        if (!confirmed) return false;
        this.stateValue = data.state;
        return true;
    }

    startPublish() {
        this.showTab("versions");
        if (this.hasPublishSummaryTarget) this.publishSummaryTarget.focus();
    }

    async publish() {
        this.busy(true);
        try {
            const body = { change_summary: this.hasPublishSummaryTarget ? this.publishSummaryTarget.value : "" };
            if (this.editableValue) body.schema = this.schema;
            const { ok, status, data } = await this.post(this.publishUrlValue, this.withState(body));
            if (ok && data.redirect) {
                this.dirty = false;
                window.location.assign(data.redirect);
                return;
            }
            if (status === 409) {
                this.setStatus("Not published: someone else changed this form after you opened it.");
                await this.alert(
                    `${data.message || "Someone else changed this form after you opened it."} `
                    + "Nothing was published and your work is still on this page. Use Save draft to keep it "
                    + "(you will be asked before it replaces theirs), check the form, then publish.",
                );
            } else if (status === 422 && Array.isArray(data.errors)) {
                // The draft itself may have been saved before the publish checks failed.
                this.rememberState(data);
                this.showErrors("The form could not be published", data.errors);
            } else {
                await this.alert("The form could not be published. Check your connection and try again.");
            }
        } catch {
            await this.alert("The form could not be published. Check your connection and try again.");
        } finally {
            this.busy(false);
        }
    }

    busy(isBusy) {
        if (this.hasSaveButtonTarget) this.saveButtonTarget.disabled = isBusy;
        this.element.setAttribute("aria-busy", isBusy ? "true" : "false");
    }

    showErrors(heading, errors) {
        if (!this.hasErrorsTarget) return;
        const list = el("ul", { className: "mb-0" });
        errors.forEach((error) => {
            const label = this.labelForPath(error.path);
            list.append(el("li", {}, el("a", {
                href: "#", "data-path": error.path, "data-action": "reports-form-designer#goToError",
            }, label ? `${label}: ${error.message}` : error.message)));
        });
        this.errorsTarget.replaceChildren(
            el("p", { className: "fw-semibold mb-1", text: `${heading}. ${errors.length} problem${errors.length === 1 ? "" : "s"} to fix:` }),
            list,
        );
        this.errorsTarget.hidden = false;
        this.errorsTarget.focus();
        this.setStatus(`${heading}.`);
    }

    clearErrors() {
        if (!this.hasErrorsTarget) return;
        this.errorsTarget.hidden = true;
        this.errorsTarget.replaceChildren();
    }

    parsePath(path) {
        const parts = String(path || "").split(".");
        if (parts[0] !== "sections" || parts.length < 2) return null;
        const section = Number(parts[1]);
        if (parts[2] === "fields" && parts.length >= 4) {
            return { section, field: Number(parts[3]), rest: parts.slice(4) };
        }
        return { section, field: null, rest: parts.slice(2) };
    }

    labelForPath(path) {
        const parsed = this.parsePath(path);
        if (!parsed) return "";
        const section = this.schema.sections[parsed.section];
        if (!section) return "";
        if (parsed.field === null) return `Section ${section.title || parsed.section + 1}`;
        const field = section.fields?.[parsed.field];
        return field ? fieldLabel(field) : "";
    }

    goToError(event) {
        event.preventDefault();
        const parsed = this.parsePath(event.currentTarget.dataset.path);
        if (!parsed || !this.schema.sections[parsed.section]) return;
        this.selected = { section: parsed.section, field: parsed.field };
        if (parsed.rest[0] === "show_if") {
            this.editingRule = { section: parsed.section, field: parsed.field };
            this.showTab("logic");
            this.renderLogic();
            this.focusRuleEditor();
            return;
        }
        this.showTab("fields");
        this.renderOutline();
        this.renderProperties();
        const prop = parsed.rest.length >= 3 && parsed.rest[0] === "columns" ? parsed.rest.slice(0, 3).join(".")
            : parsed.rest.length >= 2 && parsed.rest[0] === "options" ? "options" : parsed.rest[0];
        if (!prop || !this.focusProperty(prop)) this.focusFirstProperty();
    }

    // ----- Preview -----

    async loadPreview() {
        if (!this.hasPreviewTarget) return;
        const seq = ++this.previewSeq;
        this.previewTarget.setAttribute("aria-busy", "true");
        try {
            const response = await fetch(this.previewUrlValue, {
                method: "POST",
                headers: { "Content-Type": "application/json", Accept: "text/html", "X-Requested-With": "XMLHttpRequest", "X-CSRF-Token": this.csrfToken() },
                body: JSON.stringify({ schema: this.schema }),
            });
            const html = await response.text();
            if (seq !== this.previewSeq) return;
            if (!response.ok) throw new Error(String(response.status));
            this.previewTarget.innerHTML = html;
            this.setStatus(this.dirty ? "Preview updated with your unsaved changes." : "Preview updated.");
        } catch {
            if (seq === this.previewSeq) this.previewTarget.replaceChildren(el("p", { className: "text-danger", text: "The preview could not be loaded. Try Refresh preview." }));
        } finally {
            if (seq === this.previewSeq) this.previewTarget.setAttribute("aria-busy", "false");
        }
    }

    togglePhoneWidth(event) {
        this.previewTarget.style.maxWidth = event.currentTarget.checked ? "390px" : "";
        this.setStatus(event.currentTarget.checked ? "Preview shown at phone width." : "Preview shown at full width.");
    }

    checkPreviewAnswers(event) {
        if (!event.target.matches("[data-reports-preview-form]")) return;
        event.preventDefault();
        this.setStatus("All answers pass the form's checks. This is a preview, so nothing was submitted.");
    }

    // ----- Helpers -----

    showTab(name) {
        const has = `has${name.charAt(0).toUpperCase()}${name.slice(1)}TabTarget`;
        if (!this[has]) return;
        const button = this[`${name}TabTarget`];
        const Tab = window.bootstrap?.Tab;
        if (Tab?.getOrCreateInstance) Tab.getOrCreateInstance(button).show();
        else button.click();
    }

    focusOutline(position, role) {
        const selector = `[data-role="${role}"][data-section="${position.section}"]${position.field === null ? ":not([data-field])" : `[data-field="${position.field}"]`}`;
        let target = this.outlineTarget.querySelector(selector);
        if (target?.disabled) {
            const other = role === "up" ? "down" : "up";
            target = this.outlineTarget.querySelector(selector.replace(`data-role="${role}"`, `data-role="${other}"`));
            if (!target || target.disabled) target = this.outlineTarget.querySelector(selector.replace(`data-role="${role}"`, 'data-role="select"'));
        }
        target?.focus();
    }

    focusProperty(prop) {
        const input = this.propertiesTarget?.querySelector(`[data-prop="${prop}"]`);
        if (!input) return false;
        const focusable = input.matches("input, select, textarea, button") ? input : input.querySelector("input, select, textarea, button");
        focusable?.focus();
        return Boolean(focusable);
    }

    focusFirstProperty() {
        this.propertiesTarget?.querySelector("input:not([readonly]), textarea, select")?.focus();
    }

    async confirm(message) {
        if (window.KMP_accessibility?.confirm) return window.KMP_accessibility.confirm(message);
        return window.confirm(message);
    }

    async alert(message) {
        if (window.KMP_accessibility?.alert) return window.KMP_accessibility.alert(message);
        window.alert(message);
        return undefined;
    }
}

if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["reports-form-designer"] = ReportsFormDesignerController;

export default ReportsFormDesignerController;
