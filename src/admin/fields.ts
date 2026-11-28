// Membership → Fields: add, edit, reorder and delete member fields, saved as one JSON list
// through the REST API. The server checks everything again; this screen only helps.

type Visibility = "admin" | "member_view" | "member_edit";

interface Field {
  key: string;
  label: string;
  display_label?: string;
  type: string;
  required: boolean;
  unique: boolean;
  options: string[];
  help: string;
  types: string[];
  visibility: Visibility;
  sensitive: boolean;
  searchable: boolean;
  list: boolean;
  format: string;
  scope?: "person" | "company" | "company_primary";
  core?: boolean;
}

interface Row {
  field: Field;
  originalKey: string; // "" for fields added on this screen
  keyTouched: boolean;
}

interface Boot {
  restUrl: string;
  nonce: string;
  fields: Field[];
  counts: Record<string, number>;
  fieldTypes: Record<string, string>;
  membershipTypes: { key: string; label: string; company: boolean }[];
  templates: { key: string; label: string; fields: Field[] }[];
  i18n: Record<string, string>;
}

const root = document.getElementById("uaip-sm-fields-app");
const bootEl = document.getElementById("uaip-sm-fields-data");
if (root && bootEl) {
  start(root, JSON.parse(bootEl.textContent || "{}") as Boot);
}

function start(root: HTMLElement, boot: Boot): void {
  const t = (k: string): string => boot.i18n[k] ?? k;
  let rows: Row[] = boot.fields.map((f) => ({ field: f, originalKey: f.key, keyTouched: true }));
  let counts = boot.counts;
  let open = -1; // index of the row being edited
  let dirty = false;
  let saving = false;
  let dragFrom = -1;

  const status = el("p", { className: "uaip-sm-fields-status", role: "status" });
  status.setAttribute("aria-live", "polite");

  window.addEventListener("beforeunload", (e) => {
    if (dirty) {
      e.preventDefault();
      e.returnValue = "";
    }
  });

  function changed(): void {
    dirty = true;
    render();
  }

  function say(text: string, kind: "ok" | "error" | "" = ""): void {
    status.textContent = text;
    status.className = "uaip-sm-fields-status" + (kind ? " is-" + kind : "");
  }

  function slug(label: string): string {
    const s = label
      .toLowerCase()
      .normalize("NFKD")
      .replace(/[̀-ͯ]/g, "")
      .replace(/[^a-z0-9]+/g, "_")
      .replace(/^_+|_+$/g, "")
      .slice(0, 60);
    return /^[a-z]/.test(s) ? s : s ? "f_" + s : "";
  }

  function visibilityLabel(v: Visibility): string {
    return t("vis_" + v);
  }

  function addField(): void {
    rows.push({
      field: {
        key: "",
        label: "",
        type: "text",
        required: false,
        unique: false,
        options: [],
        help: "",
        types: [],
        visibility: "member_view",
        sensitive: false,
        searchable: false,
        list: false,
        format: "",
        scope: "person",
      },
      originalKey: "",
      keyTouched: false,
    });
    open = rows.length - 1;
    changed();
    root.querySelector<HTMLInputElement>("#uaip-sm-f-label")?.focus();
  }

  let presetKey = boot.templates.length ? boot.templates[0].key : "";

  function addPreset(key: string): void {
    const template = boot.templates.find((x) => x.key === key);
    if (!template) return;
    const have = new Set(rows.map((r) => r.field.key));
    const added: string[] = [];
    for (const f of template.fields) {
      if (!have.has(f.key)) {
        rows.push({ field: { ...f, options: [...f.options], types: [...f.types] }, originalKey: "", keyTouched: true });
        added.push(f.label);
      }
    }
    open = -1;
    changed();
    say(added.length ? t("presetAdded").replace("%s", added.join(", ")) : t("presetNothing"));
  }

  function move(from: number, to: number): void {
    if (to < 0 || to >= rows.length || from === to) return;
    const [r] = rows.splice(from, 1);
    rows.splice(to, 0, r);
    open = -1;
    changed();
    root.querySelector<HTMLButtonElement>(`[data-row="${to}"] .uaip-sm-order button:not([disabled])`)?.focus();
  }

  function remove(i: number): void {
    const r = rows[i];
    const n = counts[r.originalKey] ?? 0;
    const msg = n > 0 ? t("confirmDeleteValues").replace("%1$s", label(r.field)).replace("%2$d", String(n)) : t("confirmDelete").replace("%s", label(r.field));
    if (!window.confirm(msg)) return;
    rows.splice(i, 1);
    open = -1;
    changed();
  }

  function label(f: Field): string {
    return f.label || f.display_label || f.key;
  }

  async function save(): Promise<void> {
    if (saving) return;
    const missing = rows.find((r) => !r.field.core && (!r.field.label.trim() || !r.field.key));
    if (missing) {
      open = rows.indexOf(missing);
      render();
      say(t("needLabel"), "error");
      return;
    }
    saving = true;
    say(t("saving"));
    render();
    try {
      const res = await fetch(boot.restUrl, {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json", "X-WP-Nonce": boot.nonce },
        body: JSON.stringify({ fields: rows.map((r) => ({ ...r.field, original_key: r.originalKey })) }),
      });
      const data = await res.json();
      if (!res.ok) {
        const list: string[] = data?.data?.errors ?? [];
        say(list.length ? list.join(" ") : data?.message || t("saveFailed"), "error");
      } else {
        rows = (data.fields as Field[]).map((f) => ({ field: f, originalKey: f.key, keyTouched: true }));
        counts = data.counts;
        open = -1;
        dirty = false;
        say(t("saved"), "ok");
      }
    } catch {
      say(t("saveFailed"), "error");
    } finally {
      saving = false;
      render();
    }
  }

  function editor(r: Row, i: number): HTMLElement {
    const f = r.field;
    const core = !!f.core;
    const wrap = el("div", { className: "uaip-sm-field-editor" });
    const cb = (text: string, checked: boolean, fn: (v: boolean) => void): HTMLLabelElement =>
      checkbox(text, checked, (v) => {
        fn(v);
        dirty = true;
      });

    const labelInput = input("uaip-sm-f-label", f.label, (v) => {
      f.label = v;
      if (!r.keyTouched && !r.originalKey) f.key = slug(v);
      dirty = true;
      keyInput.value = f.key;
      syncTitle();
    });
    labelInput.placeholder = core ? f.display_label || "" : "";
    wrap.append(rowOf(t("label"), labelInput, core ? t("coreLabelHelp") : "", "uaip-sm-f-label"));

    const keyInput = input("uaip-sm-f-key", f.key, (v) => {
      f.key = v.toLowerCase().replace(/[^a-z0-9_]/g, "");
      r.keyTouched = true;
      dirty = true;
      keyWarn.hidden = !(r.originalKey && f.key !== r.originalKey && (counts[r.originalKey] ?? 0) > 0);
      syncTitle();
    });
    keyInput.className = "regular-text code";
    keyInput.readOnly = core;
    keyInput.maxLength = 63;
    const keyWarn = el("p", { className: "description uaip-sm-warn", textContent: t("keyChangeWarn") });
    keyWarn.hidden = true;
    const keyBox = el("div");
    keyBox.append(keyInput, keyWarn);
    wrap.append(rowOf(t("key"), keyBox, core ? "" : t("keyHelp"), "uaip-sm-f-key"));

    if (!core) {
      const typeSelect = el("select", { id: "uaip-sm-f-type" });
      for (const [k, v] of Object.entries(boot.fieldTypes)) typeSelect.append(new Option(v, k, false, k === f.type));
      typeSelect.addEventListener("change", () => {
        f.type = typeSelect.value;
        changed();
      });
      wrap.append(rowOf(t("type"), typeSelect, r.originalKey && (counts[r.originalKey] ?? 0) > 0 ? t("typeChangeWarn") : "", "uaip-sm-f-type"));

      if (f.type === "select") {
        const ta = el("textarea", { id: "uaip-sm-f-options", rows: 4, className: "regular-text" });
        ta.value = f.options.join("\n");
        ta.addEventListener("input", () => {
          f.options = ta.value.split("\n").map((s) => s.trim()).filter(Boolean);
          dirty = true;
        });
        wrap.append(rowOf(t("options"), ta, t("optionsHelp"), "uaip-sm-f-options"));
      }
      if (f.type === "id_number") {
        wrap.append(rowOf(t("format"), cb(t("formatMykad"), f.format === "mykad", (v) => (f.format = v ? "mykad" : "")), ""));
      }
    }

    if (f.type !== "heading") {
      const help = input("uaip-sm-f-help", f.help, (v) => {
        f.help = v;
        dirty = true;
      });
      help.className = "large-text";
      wrap.append(rowOf(t("help"), help, "", "uaip-sm-f-help"));

      const vis = el("fieldset");
      vis.append(el("legend", { className: "screen-reader-text", textContent: t("visibility") }));
      const allowEdit = !f.sensitive && (!core || f.key === "email");
      for (const v of ["admin", "member_view", "member_edit"] as Visibility[]) {
        if (v === "member_edit" && !allowEdit) continue;
        const radio = el("input", { type: "radio", name: "uaip-sm-f-vis", value: v, checked: f.visibility === v });
        radio.addEventListener("change", () => {
          f.visibility = v;
          dirty = true;
        });
        const l = el("label");
        l.append(radio, " " + visibilityLabel(v));
        vis.append(l, el("br"));
      }
      wrap.append(rowOf(t("visibility"), vis, ""));

      const flags = el("fieldset");
      flags.append(el("legend", { className: "screen-reader-text", textContent: t("flags") }));
      if (!core) {
        flags.append(cb(t("required"), f.required, (v) => (f.required = v)), el("br"));
        if (f.type !== "checkbox" && f.type !== "textarea") flags.append(cb(t("unique"), f.unique, (v) => (f.unique = v)), el("br"));
        flags.append(
          cb(t("sensitive"), f.sensitive, (v) => {
            f.sensitive = v;
            if (v && f.visibility === "member_edit") f.visibility = "member_view";
            changed();
          }),
          el("br"),
        );
        flags.append(cb(t("searchable"), f.searchable, (v) => (f.searchable = v)), el("br"));
      }
      flags.append(cb(t("inList"), f.list, (v) => (f.list = v)));
      wrap.append(rowOf(t("flags"), flags, ""));
    }

    if (!core && f.type !== "heading" && boot.membershipTypes.some((mt) => mt.company)) {
      const scopes = el("fieldset");
      scopes.append(el("legend", { className: "screen-reader-text", textContent: t("scope") }));
      for (const sc of ["person", "company", "company_primary"] as const) {
        const radio = el("input", { type: "radio", name: "uaip-sm-f-scope", value: sc, checked: (f.scope ?? "person") === sc });
        radio.addEventListener("change", () => {
          f.scope = sc;
          dirty = true;
        });
        const l = el("label");
        l.append(radio, " " + t("scope_" + sc));
        scopes.append(l, el("br"));
      }
      wrap.append(rowOf(t("scope"), scopes, ""));
    }

    if (!core && boot.membershipTypes.length > 1) {
      const types = el("fieldset");
      types.append(el("legend", { className: "screen-reader-text", textContent: t("appliesTo") }));
      for (const mt of boot.membershipTypes) {
        types.append(
          cb(mt.label, f.types.includes(mt.key), (v) => {
            f.types = v ? [...f.types, mt.key] : f.types.filter((k) => k !== mt.key);
          }),
          el("br"),
        );
      }
      wrap.append(rowOf(t("appliesTo"), types, t("appliesToHelp")));
    }

    const done = el("button", { type: "button", className: "button", textContent: t("done") });
    done.addEventListener("click", () => {
      open = -1;
      render();
      root.querySelector<HTMLButtonElement>(`[data-edit="${i}"]`)?.focus();
    });
    wrap.append(el("p", {}, [done]));

    function syncTitle(): void {
      const cell = root.querySelector<HTMLElement>(`[data-row="${i}"] .uaip-sm-f-title`);
      if (cell) cell.textContent = label(f) || t("newField");
      const keyCell = root.querySelector<HTMLElement>(`[data-row="${i}"] .uaip-sm-f-keycell`);
      if (keyCell) keyCell.textContent = f.key;
    }
    return wrap;
  }

  function render(): void {
    const focusId = (document.activeElement as HTMLElement | null)?.id || "";
    root.textContent = "";

    const bar = el("p", { className: "uaip-sm-fields-bar" });
    const add = el("button", { type: "button", className: "button", textContent: t("add") });
    add.addEventListener("click", addField);
    bar.append(add, " ");
    if (boot.templates.length) {
      const label = el("label", { htmlFor: "uaip-sm-f-template", textContent: t("preset") });
      const pick = el("select", { id: "uaip-sm-f-template" });
      for (const tpl of boot.templates) pick.append(el("option", { value: tpl.key, textContent: tpl.label }));
      pick.value = presetKey;
      pick.addEventListener("change", () => (presetKey = pick.value));
      const preset = el("button", { type: "button", className: "button", textContent: t("presetAdd") });
      preset.addEventListener("click", () => addPreset(pick.value));
      bar.append(" ", label, " ", pick, " ", preset, " ");
    }
    const saveBtn = el("button", { type: "button", className: "button button-primary", textContent: saving ? t("saving") : t("save"), disabled: saving });
    saveBtn.id = "uaip-sm-fields-save";
    saveBtn.addEventListener("click", () => void save());
    bar.append(saveBtn);
    root.append(bar, status);

    const table = el("table", { className: "widefat striped uaip-sm-fields-table" });
    const head = el("tr");
    for (const h of [t("order"), t("label"), t("key"), t("type"), t("visibility"), t("flags"), t("values"), t("actions")]) {
      const th = el("th", { scope: "col" });
      // The order and action columns have no visible title, only one for screen readers.
      if (h === t("order") || h === t("actions")) th.append(el("span", { className: "screen-reader-text", textContent: h }));
      else th.textContent = h;
      head.append(th);
    }
    table.append(el("thead", {}, [head]));
    const body = el("tbody");

    rows.forEach((r, i) => {
      const f = r.field;
      const tr = el("tr", { className: f.type === "heading" ? "is-heading" : "" });
      tr.dataset.row = String(i);
      tr.draggable = true;
      tr.addEventListener("dragstart", (e) => {
        dragFrom = i;
        e.dataTransfer?.setData("text/plain", String(i));
        tr.classList.add("is-dragging");
      });
      tr.addEventListener("dragover", (e) => {
        e.preventDefault();
      });
      tr.addEventListener("drop", (e) => {
        e.preventDefault();
        if (dragFrom !== -1) move(dragFrom, i);
        dragFrom = -1;
      });
      tr.addEventListener("dragend", () => tr.classList.remove("is-dragging"));

      const order = el("td", { className: "uaip-sm-order" });
      const up = el("button", { type: "button", className: "button-link", textContent: "↑", disabled: i === 0 });
      up.setAttribute("aria-label", t("moveUp").replace("%s", label(f)));
      up.addEventListener("click", () => move(i, i - 1));
      const down = el("button", { type: "button", className: "button-link", textContent: "↓", disabled: i === rows.length - 1 });
      down.setAttribute("aria-label", t("moveDown").replace("%s", label(f)));
      down.addEventListener("click", () => move(i, i + 1));
      order.append(el("span", { className: "uaip-sm-drag", textContent: "⋮⋮", ariaHidden: "true" }), up, down);

      const title = el("td");
      title.append(el("strong", { className: "uaip-sm-f-title", textContent: label(f) || t("newField") }));
      if (f.core) title.append(" ", el("span", { className: "uaip-sm-badge", textContent: t("core") }));

      const flags: string[] = [];
      if (f.required) flags.push(t("required"));
      if (f.unique) flags.push(t("unique"));
      if (f.sensitive) flags.push(t("sensitive"));
      if (f.searchable) flags.push(t("searchable"));
      if (f.list) flags.push(t("inList"));
      if (f.scope && f.scope !== "person" && boot.membershipTypes.some((mt) => mt.company)) flags.push(t("scopeShort_" + f.scope));

      const actions = el("td", { className: "uaip-sm-actions" });
      const edit = el("button", { type: "button", className: "button-link", textContent: open === i ? t("close") : t("edit") });
      edit.dataset.edit = String(i);
      edit.setAttribute("aria-expanded", String(open === i));
      edit.addEventListener("click", () => {
        open = open === i ? -1 : i;
        render();
      });
      actions.append(edit);
      if (!f.core) {
        const del = el("button", { type: "button", className: "button-link button-link-delete", textContent: t("delete") });
        del.addEventListener("click", () => remove(i));
        actions.append(" | ", del);
      }

      tr.append(
        order,
        title,
        el("td", { className: "uaip-sm-f-keycell" }, [el("code", { textContent: f.key })]),
        el("td", { textContent: boot.fieldTypes[f.type] ?? f.type }),
        el("td", { textContent: f.type === "heading" ? "" : visibilityLabel(f.visibility) }),
        el("td", { textContent: flags.join(", ") }),
        el("td", { textContent: f.type === "heading" ? "" : String(counts[r.originalKey] ?? 0) }),
        actions,
      );
      body.append(tr);

      if (open === i) {
        const er = el("tr", { className: "uaip-sm-editor-row" });
        const td = el("td", { colSpan: 8 });
        td.append(editor(r, i));
        er.append(td);
        body.append(er);
      }
    });
    table.append(body);
    root.append(table);

    if (focusId) document.getElementById(focusId)?.focus();
  }

  render();
}

// --- tiny DOM helpers -----------------------------------------------------------------

function el<K extends keyof HTMLElementTagNameMap>(tag: K, props: Partial<HTMLElementTagNameMap[K]> & Record<string, unknown> = {}, children: (Node | string)[] = []): HTMLElementTagNameMap[K] {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (k === "role" || k === "scope") node.setAttribute(k, String(v));
    else if (k === "ariaHidden") node.setAttribute("aria-hidden", String(v));
    else (node as unknown as Record<string, unknown>)[k] = v;
  }
  node.append(...children);
  return node;
}

function input(id: string, value: string, onInput: (v: string) => void): HTMLInputElement {
  const i = el("input", { type: "text", id, className: "regular-text", value });
  i.addEventListener("input", () => onInput(i.value));
  return i;
}

function checkbox(text: string, checked: boolean, onChange: (v: boolean) => void): HTMLLabelElement {
  const box = el("input", { type: "checkbox", checked });
  box.addEventListener("change", () => onChange(box.checked));
  const l = el("label");
  l.append(box, " " + text);
  return l;
}

function rowOf(title: string, control: HTMLElement, help: string, forId = ""): HTMLElement {
  const row = el("div", { className: "uaip-sm-editor-field" });
  const lab = el(forId ? "label" : "span", { className: "uaip-sm-editor-label", textContent: title });
  if (forId) (lab as HTMLLabelElement).htmlFor = forId;
  else if (control.id) (lab as HTMLElement).id = control.id + "-label";
  const box = el("div", { className: "uaip-sm-editor-control" });
  box.append(control);
  if (help) box.append(el("p", { className: "description", textContent: help }));
  row.append(lab, box);
  return row;
}

export {};
