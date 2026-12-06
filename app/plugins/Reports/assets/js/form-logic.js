/**
 * Shared report-form logic for the renderer and the designer: show-rule evaluation, plain-words
 * rule descriptions, rule checks and schema editing helpers. Mirrors the server's
 * Reports\Services\FormSchemaValidator; the server stays the authority.
 */

export const INPUT_TYPES_WITHOUT_ANSWER = ['heading', 'display_text', 'data_block'];

export const PICKER_TYPES = ['member', 'branch', 'office', 'gathering', 'activity'];

export const OPTION_TYPES = ['select', 'radio', 'checklist'];

export const TABLE_COLUMN_TYPES = ['text', 'number', 'date', 'yes_no', 'select', 'member'];

const KEY_PATTERN = /^[a-z][a-z0-9_]{0,62}$/;

/** Whether an answer counts as empty for "is answered" tests. */
export function isEmptyValue(value) {
    if (value === null || value === undefined || value === false) return true;
    if (typeof value === 'string') return value.trim() === '';
    if (typeof value === 'number') return Number.isNaN(value);
    if (Array.isArray(value)) return value.length === 0;
    return false;
}

function valuesEqual(value, target) {
    if (typeof target === 'boolean') return value === target;
    if (typeof target === 'number') {
        return value !== null && value !== '' && value !== undefined && Number(value) === target;
    }
    if (typeof target === 'string') return typeof value === 'string' && value.trim() === target.trim();
    return false;
}

/**
 * Evaluate a show rule. `valueOf(key)` returns the current answer, or null for an unanswered or
 * hidden question. A missing rule means "always shown".
 */
export function evaluateCondition(condition, valueOf) {
    if (!condition || typeof condition !== 'object' || Array.isArray(condition)) return true;
    if (Array.isArray(condition.all)) return condition.all.every((c) => evaluateCondition(c, valueOf));
    if (Array.isArray(condition.any)) return condition.any.some((c) => evaluateCondition(c, valueOf));
    const value = valueOf(condition.field);
    if ('not_empty' in condition) return !isEmptyValue(value);
    if ('equals' in condition) return valuesEqual(value, condition.equals);
    if ('in' in condition) return Array.isArray(condition.in) && condition.in.some((t) => valuesEqual(value, t));
    if ('includes' in condition) return Array.isArray(value) && value.includes(condition.includes);
    return true;
}

/** Sections and fields in form order. */
export function flattenItems(schema) {
    const items = [];
    (schema?.sections || []).forEach((section, s) => {
        items.push({ kind: 'section', key: section.key, label: section.title || section.key, section: s, item: section });
        (section.fields || []).forEach((field, f) => {
            items.push({ kind: 'field', key: field.key, label: fieldLabel(field), type: field.type, section: s, field: f, item: field });
        });
    });
    return items;
}

/** The text that names a field to people. */
export function fieldLabel(field) {
    const text = field?.label || field?.statement || field?.text || field?.key || '';
    return String(text).replace(/\s+/g, ' ').trim();
}

/** Whether a field type stores an answer. */
export function isInputType(type) {
    return Boolean(type) && !INPUT_TYPES_WITHOUT_ANSWER.includes(type);
}

/** Tests a show rule can apply to a field of this type. */
export function testsForType(type) {
    switch (type) {
        case 'yes_no':
            return ['equals', 'not_empty'];
        case 'attestation':
            return ['not_empty'];
        case 'select':
        case 'radio':
            return ['equals', 'in', 'not_empty'];
        case 'checklist':
            return ['includes', 'not_empty'];
        case 'number':
        case 'text':
        case 'email':
        case 'date':
            return ['equals', 'not_empty'];
        default:
            return isInputType(type) ? ['not_empty'] : [];
    }
}

function quote(text) {
    return `“${text}”`;
}

function describeValue(value) {
    if (value === true) return 'Yes';
    if (value === false) return 'No';
    return quote(String(value));
}

function joinWords(words, conjunction) {
    if (words.length <= 1) return words.join('');
    return `${words.slice(0, -1).join(', ')} ${conjunction} ${words[words.length - 1]}`;
}

/** Plain words for a condition or group, for example `“Demo coming up” is Yes`. */
export function describeCondition(condition, fieldsByKey) {
    if (!condition || typeof condition !== 'object') return '';
    for (const [group, word] of [['all', 'and'], ['any', 'or']]) {
        if (Array.isArray(condition[group])) {
            const parts = condition[group].map((c) => {
                const text = describeCondition(c, fieldsByKey);
                return c && (Array.isArray(c.all) || Array.isArray(c.any)) && c[Object.keys(c)[0]].length > 1
                    ? `(${text})` : text;
            });
            return joinWords(parts, word);
        }
    }
    const field = fieldsByKey[condition.field];
    const name = field ? quote(fieldLabel(field)) : `${quote(String(condition.field ?? ''))} (missing question)`;
    if ('not_empty' in condition) return `${name} is answered`;
    if ('equals' in condition) return `${name} is ${describeValue(condition.equals)}`;
    if ('in' in condition) {
        return `${name} is ${joinWords((condition.in || []).map(describeValue), 'or')}`;
    }
    if ('includes' in condition) return `${name} includes ${describeValue(condition.includes)}`;
    return `${name} (unknown test)`;
}

/** Plain words for a whole rule: `Show “Readiness” when “Demo coming up” is Yes`. */
export function describeRule(ownerLabel, condition, fieldsByKey) {
    return `Show ${quote(ownerLabel)} when ${describeCondition(condition, fieldsByKey)}`;
}

/** Every field in the schema by key. */
export function fieldsByKey(schema) {
    const map = {};
    flattenItems(schema).forEach((entry) => {
        if (entry.kind === 'field' && entry.key) map[entry.key] = entry.item;
    });
    return map;
}

function conditionFields(condition, found = []) {
    if (!condition || typeof condition !== 'object') return found;
    for (const group of ['all', 'any']) {
        if (Array.isArray(condition[group])) {
            condition[group].forEach((c) => conditionFields(c, found));
            return found;
        }
    }
    found.push(condition.field);
    return found;
}

/**
 * Problems with each show rule, by the key of the section or field that owns it: references to
 * missing, later, display-only or own questions.
 */
export function ruleProblems(schema) {
    const problems = {};
    const items = flattenItems(schema);
    const position = {};
    items.forEach((entry, index) => {
        if (entry.key && !(entry.key in position)) position[entry.key] = index;
    });
    items.forEach((entry, index) => {
        const rule = entry.item?.show_if;
        if (!rule) return;
        const messages = [];
        conditionFields(rule).forEach((key) => {
            const target = items[position[key]];
            if (key === entry.key) {
                messages.push('The rule depends on its own question.');
            } else if (!target || target.kind !== 'field') {
                messages.push(`The rule uses a question that no longer exists (${quote(String(key ?? ''))}).`);
            } else if (position[key] > index) {
                messages.push(`The rule uses ${quote(target.label)}, which comes later. Move it above, or change the rule.`);
            } else if (!isInputType(target.type)) {
                messages.push(`${quote(target.label)} is display text and has no answer to test.`);
            }
        });
        if (messages.length) problems[entry.key] = messages;
    });
    return problems;
}

/** Questions that a rule on the item at (section, field) may use: earlier answer-bearing fields. */
export function earlierInputFields(schema, sectionIndex, fieldIndex = null) {
    const result = [];
    for (const entry of flattenItems(schema)) {
        const isOwner = fieldIndex === null
            ? entry.kind === 'section' && entry.section === sectionIndex
            : entry.kind === 'field' && entry.section === sectionIndex && entry.field === fieldIndex;
        if (isOwner) break;
        if (entry.kind === 'field' && isInputType(entry.type) && entry.key) result.push(entry.item);
    }
    return result;
}

/** A unique key generated from a label, for example "Newcomers this month" → "newcomers_this_month". */
export function keyFromLabel(label, existingKeys = []) {
    let base = String(label || '')
        .toLowerCase()
        .normalize('NFKD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 50)
        .replace(/_+$/g, '');
    if (!base) base = 'question';
    if (!/^[a-z]/.test(base)) base = `q_${base}`;
    const taken = new Set(existingKeys);
    let key = base;
    let n = 2;
    while (taken.has(key)) key = `${base}_${n++}`;
    return key;
}

/** Whether a key is well formed. */
export function isValidKey(key) {
    return typeof key === 'string' && KEY_PATTERN.test(key);
}

/** Every section, field and column key in the schema. */
export function allKeys(schema) {
    return flattenItems(schema).map((entry) => entry.key).filter(Boolean);
}

/**
 * Move the field at (s, f) up (-1) or down (+1). At the edge of a section it moves into the end of
 * the previous section or the start of the next. Returns the new position, or null when it can't move.
 */
export function moveField(schema, s, f, direction) {
    const sections = schema.sections;
    const fields = sections[s].fields;
    const target = f + direction;
    if (target >= 0 && target < fields.length) {
        [fields[f], fields[target]] = [fields[target], fields[f]];
        return { section: s, field: target };
    }
    const otherSection = s + direction;
    if (otherSection < 0 || otherSection >= sections.length) return null;
    const [field] = fields.splice(f, 1);
    const other = sections[otherSection].fields;
    if (direction < 0) {
        other.push(field);
        return { section: otherSection, field: other.length - 1 };
    }
    other.unshift(field);
    return { section: otherSection, field: 0 };
}

/** Move the item at `index` of a list one place. Returns the new index, or null. */
export function moveInList(list, index, direction) {
    const target = index + direction;
    if (target < 0 || target >= list.length) return null;
    [list[index], list[target]] = [list[target], list[index]];
    return target;
}

/** A new field of the given type with sensible defaults. */
export function newField(type, existingKeys, typeLabel = 'Question') {
    const label = `New ${typeLabel.toLowerCase()} question`;
    const field = { key: keyFromLabel(label, existingKeys), type };
    if (type === 'heading' || type === 'display_text') {
        field.text = type === 'heading' ? 'New heading' : 'New text';
        field.key = keyFromLabel(field.text, existingKeys);
    } else if (type === 'attestation') {
        field.statement = 'I confirm this report is accurate.';
        field.key = keyFromLabel('attestation', existingKeys);
    } else {
        field.label = label;
    }
    if (OPTION_TYPES.includes(type)) field.options = ['Option 1', 'Option 2'];
    if (type === 'table') field.columns = [{ key: 'column_1', label: 'Column 1', type: 'text' }];
    return field;
}
