/**
 * Data block settings for the report form designer: the properties panel for a `data_block` field and
 * the edits it makes. Mirrors what Reports\Services\FormSchemaValidator accepts for each source in
 * Reports\Services\ReportDataSources; the server stays the authority.
 */

/** Filter name => how the designer asks for it. */
export const FILTERS = {
    gathering_type_ids: { label: "Only these gathering types", choices: "gathering_types" },
    exclude_gathering_type_ids: { label: "Leave out these gathering types", choices: "gathering_types" },
    activity_ids: { label: "Only these activities", choices: "activities" },
    award_domain_ids: { label: "Only awards of these domains", choices: "award_domains" },
    office_ids: { label: "Only these offices", choices: "offices" },
    department_ids: { label: "Only offices of these departments", choices: "departments" },
    form_ids: { label: "Only these report forms", choices: "forms" },
    question_keys: { label: "Questions to show", choices: "form_fields", numeric: false, help: "Leave all unticked to show every question. Sensitive questions are never shown." },
    approved_by_filer: { label: "Only authorizations the filer approved" },
    deputies_only: { label: "Only deputies" },
    own_deputies: { label: "Only deputies of this report's office" },
    reports_to_own_office: { label: "Only offices that report to this report's office" },
};

const MODES = [
    ["table", "Table"],
    ["summary", "Summary"],
    ["table_and_summary", "Table and summary"],
];

/**
 * Questions of the form being designed, for the previous-report block: input fields that aren't
 * sensitive, as [key, label] pairs.
 */
export function questionChoices(schema) {
    const skip = new Set(["heading", "display_text", "data_block"]);
    const choices = [];
    (schema?.sections || []).forEach((section) => (section?.fields || []).forEach((field) => {
        if (!field?.key || skip.has(field.type) || field.sensitive) return;
        choices.push([field.key, field.label || field.key]);
    }));
    return choices;
}

/** A new data block field for a source. */
export function newDataBlock(sourceKey, catalogue, key) {
    const source = catalogue.sources?.[sourceKey] || {};
    const field = { key, type: "data_block", label: source.label || "Data block", source: sourceKey };
    if (source.scoped) field.scope = "branch";
    if (source.periodic) field.period = "report_period";
    return field;
}

/** Remove settings the field's source doesn't accept, after the source changes. */
export function resetForSource(field, catalogue) {
    const source = catalogue.sources?.[field.source] || {};
    if (!source.scoped) {
        delete field.scope;
        delete field.region_type;
    } else if (!field.scope) {
        field.scope = "branch";
    }
    if (!source.periodic) {
        delete field.period;
        delete field.rolling_days;
    } else if (!field.period) {
        field.period = "report_period";
    }
    delete field.filters;
    delete field.with;
    delete field.display;
    field.label = source.label || field.label;
}

/**
 * Apply one edit from the panel. `input.dataset.blockProp` names the setting; list settings read every
 * ticked box with the same name from `container`.
 */
export function applyBlockEdit(field, input, catalogue, container) {
    const prop = input.dataset.blockProp;
    const listValues = () => [...container.querySelectorAll(`[data-block-prop="${prop}"]:checked`)]
        .map((box) => (box.dataset.numeric === "true" ? Number(box.value) : box.value));
    switch (prop) {
        case "source":
            field.source = input.value;
            resetForSource(field, catalogue);
            return { rerender: true };
        case "scope":
            field.scope = input.value;
            if (field.scope !== "region") delete field.region_type;
            else field.region_type = field.region_type || "Region";
            return { rerender: true };
        case "region_type":
            field.region_type = input.value;
            return {};
        case "period":
            field.period = input.value;
            if (field.period === "rolling") field.rolling_days = field.rolling_days || 90;
            else delete field.rolling_days;
            return { rerender: true };
        case "rolling_days": {
            const days = Math.trunc(Number(input.value));
            if (input.value.trim() === "" || Number.isNaN(days)) delete field.rolling_days;
            else field.rolling_days = days;
            return {};
        }
        case "display.mode":
            field.display = { ...(field.display || {}), mode: input.value };
            return { rerender: true };
        case "display.empty_text":
            field.display = { ...(field.display || {}) };
            if (input.value.trim() === "") delete field.display.empty_text;
            else field.display.empty_text = input.value;
            break;
        case "display.columns":
        case "display.summary": {
            const name = prop.split(".")[1];
            field.display = { ...(field.display || {}) };
            const values = listValues();
            if (values.length) field.display[name] = values;
            else delete field.display[name];
            break;
        }
        case "with": {
            const values = listValues();
            if (values.length) field.with = values;
            else delete field.with;
            return {};
        }
        default:
            if (prop?.startsWith("filters.")) {
                const name = prop.slice("filters.".length);
                field.filters = { ...(field.filters || {}) };
                if (FILTERS[name]?.choices) {
                    const values = listValues();
                    if (values.length) field.filters[name] = values;
                    else delete field.filters[name];
                } else if (input.checked) {
                    field.filters[name] = true;
                } else {
                    delete field.filters[name];
                }
                if (!Object.keys(field.filters).length) delete field.filters;
            }
            return {};
    }
    if (field.display && !Object.keys(field.display).length) delete field.display;
    return {};
}

/**
 * Properties panel content for a data block. `h` builds elements and `uid` makes ids (the designer's
 * helpers), so the panel matches the rest of the designer.
 */
export function blockProperties(field, catalogue, h, uid) {
    const sources = catalogue.sources || {};
    const source = sources[field.source] || null;
    const nodes = [];
    const action = (event) => `${event}->reports-form-designer#updateBlock`;

    const select = (label, prop, options, value, help) => {
        const id = uid("reports-block");
        const node = h("select", {
            className: "form-select form-select-sm", id, "data-block-prop": prop, "data-action": action("change"),
            "aria-describedby": help ? `${id}-help` : null,
        });
        options.forEach(([optionValue, optionLabel]) => node.append(h("option", {
            value: optionValue, text: optionLabel, selected: optionValue === value,
        })));
        return h("div", { className: "mb-3" },
            h("label", { className: "form-label", for: id, text: label }),
            node,
            help ? h("div", { className: "form-text", id: `${id}-help`, text: help }) : null);
    };
    const checks = (legend, prop, options, selected, numeric, help) => {
        const chosen = new Set(selected || []);
        const group = h("fieldset", { className: "mb-3" }, h("legend", { className: "fs-6", text: legend }));
        if (!options.length) group.append(h("p", { className: "small text-body-secondary", text: "There is nothing to choose from yet." }));
        options.forEach(([value, label]) => {
            const id = uid("reports-block");
            group.append(h("div", { className: "form-check" },
                h("input", {
                    type: "checkbox", className: "form-check-input", id, value: String(value),
                    checked: chosen.has(value), "data-block-prop": prop, "data-numeric": numeric ? "true" : "false",
                    "data-action": action("change"),
                }),
                h("label", { className: "form-check-label", for: id, text: label })));
        });
        if (help) group.append(h("div", { className: "form-text", text: help }));
        return group;
    };
    const text = (label, prop, value, help, type = "text") => {
        const id = uid("reports-block");
        return h("div", { className: "mb-3" },
            h("label", { className: "form-label", for: id, text: label }),
            h("input", {
                type, className: "form-control form-control-sm", id, value: value ?? "",
                min: type === "number" ? 1 : null, max: type === "number" ? 731 : null,
                "data-block-prop": prop, "data-action": action("input"),
                "aria-describedby": help ? `${id}-help` : null,
            }),
            help ? h("div", { className: "form-text", id: `${id}-help`, text: help }) : null);
    };

    nodes.push(select(
        "What it shows",
        "source",
        Object.entries(sources).map(([key, s]) => [key, s.available ? s.label : `${s.label} (not available in this kingdom)`]),
        field.source,
        "Changing this clears the block's other settings.",
    ));
    if (!source) {
        nodes.push(h("p", { className: "text-danger", text: "Choose what the data block shows." }));
        return nodes;
    }
    if (!source.available) {
        nodes.push(h("p", { className: "small text-body-secondary", text: "This kingdom doesn't use the module behind this block, so filers will see \"not available\"." }));
    }
    if (source.scoped) {
        nodes.push(select("Branches it covers", "scope", source.scopes || catalogue.scopes || [], field.scope || "branch"));
        if (field.scope === "gathering") {
            nodes.push(h("p", { className: "small text-body-secondary", text: "Shows the gathering the report is filed about. Use it on catalog forms whose reports are about a gathering." }));
        }
        if (field.scope === "region") {
            nodes.push(text("Branch type of a region", "region_type", field.region_type, "The nearest branch above the report's branch with this type, and every branch under it."));
        }
    }
    if (source.periodic) {
        nodes.push(select("Dates it covers", "period", catalogue.periods || [], field.period || "report_period"));
        if (field.period === "rolling") nodes.push(text("Number of days", "rolling_days", field.rolling_days, "From 1 to 731 days before the report is filed.", "number"));
    }
    (source.filters || []).forEach((name) => {
        const filter = FILTERS[name];
        if (!filter) return;
        const current = (field.filters || {})[name];
        if (filter.choices) {
            nodes.push(checks(filter.label, `filters.${name}`, (catalogue.choices || {})[filter.choices] || [], current, filter.numeric !== false, filter.help || "Leave all unticked for no limit."));
        } else {
            const id = uid("reports-block");
            nodes.push(h("div", { className: "form-check mb-3" },
                h("input", {
                    type: "checkbox", className: "form-check-input", id, checked: current === true,
                    "data-block-prop": `filters.${name}`, "data-action": action("change"),
                }),
                h("label", { className: "form-check-label", for: id, text: filter.label })));
        }
    });
    if ((source.with || []).length) {
        nodes.push(checks("Extra details", "with", source.with, field.with, false));
    }
    const display = field.display || {};
    if ((source.summary || []).length) {
        nodes.push(select("Show as", "display.mode", MODES, display.mode || "table"));
    }
    if ((display.mode || "table") !== "summary") {
        nodes.push(checks("Columns", "display.columns", source.columns || [], display.columns, false, "Leave all unticked to show every column."));
    }
    if ((display.mode || "table") !== "table" && (source.summary || []).length) {
        nodes.push(checks("Summary", "display.summary", source.summary, display.summary, false, "Leave all unticked to show every summary."));
    }
    nodes.push(text("Text when there is nothing to show", "display.empty_text", display.empty_text));
    return nodes;
}
