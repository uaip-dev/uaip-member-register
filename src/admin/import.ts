// Import step 3: runs the dry run in batches, shows what would happen, then runs the import
// the same way. Each batch is one JSON request; reloading the page continues where it was.

interface Counts {
  created: number;
  updated: number;
  unchanged: number;
  skipped: number;
  errors: number;
}

interface Progress {
  mode: "check" | "run";
  done: boolean;
  rows: number;
  total: number;
  counts: Counts;
  issues: { row: number; id: string; message: string }[];
}

interface Boot {
  restUrl: string;
  nonce: string;
  total: number;
  membersUrl: string;
  mapUrl: string;
  cancelUrl: string;
  i18n: Record<string, string>;
}

const app = document.getElementById("uaip-sm-import-app");
const bootEl = document.getElementById("uaip-sm-import-data");
if (app && bootEl) {
  run(app, JSON.parse(bootEl.textContent || "{}") as Boot);
}

function run(app: HTMLElement, boot: Boot): void {
  const t = (k: string): string => boot.i18n[k] ?? k;
  const againUrl = app.dataset.importAgain || boot.mapUrl;

  const status = document.createElement("p");
  status.setAttribute("role", "status");
  status.setAttribute("aria-live", "polite");
  const bar = document.createElement("progress");
  bar.className = "uaip-sm-progress";
  bar.max = Math.max(1, boot.total);
  bar.value = 0;
  const result = document.createElement("div");
  app.append(status, bar, result);

  async function step(mode: "check" | "run"): Promise<Progress> {
    const res = await fetch(boot.restUrl, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", "X-WP-Nonce": boot.nonce },
      body: JSON.stringify({ mode }),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data?.message || t("failed"));
    return data as Progress;
  }

  async function loop(mode: "check" | "run"): Promise<Progress | null> {
    status.textContent = mode === "check" ? t("checking") : t("importing");
    bar.hidden = false;
    try {
      for (;;) {
        const p = await step(mode);
        bar.value = p.rows;
        status.textContent = (mode === "check" ? t("checking") : t("importing")) + " " + t("progress").replace("%1$d", String(p.rows)).replace("%2$d", String(p.total));
        if (p.done) return p;
      }
    } catch (e) {
      status.textContent = e instanceof Error ? e.message : t("failed");
      return null;
    }
  }

  function countsTable(p: Progress): HTMLTableElement {
    const rows: [keyof Counts, string][] =
      p.mode === "check"
        ? [
            ["created", t("willCreate")],
            ["updated", t("willUpdate")],
            ["unchanged", t("unchanged")],
            ["skipped", t("skipped")],
            ["errors", t("errors")],
          ]
        : [
            ["created", t("created")],
            ["updated", t("updated")],
            ["unchanged", t("unchanged")],
            ["skipped", t("skipped")],
            ["errors", t("errors")],
          ];
    const table = document.createElement("table");
    table.className = "widefat striped uaip-sm-counts";
    const body = table.createTBody();
    for (const [key, label] of rows) {
      if (key !== "created" && key !== "errors" && p.counts[key] === 0) continue;
      const tr = body.insertRow();
      tr.className = "is-" + key;
      tr.insertCell().textContent = label;
      tr.insertCell().textContent = String(p.counts[key]);
    }
    return table;
  }

  function issuesTable(p: Progress): HTMLElement {
    const box = document.createElement("div");
    if (!p.issues.length) return box;
    const h = document.createElement("h2");
    h.textContent = t("issues");
    const table = document.createElement("table");
    table.className = "widefat striped uaip-sm-issues";
    const head = table.createTHead().insertRow();
    for (const label of [t("row"), t("member"), t("problem")]) {
      const th = document.createElement("th");
      th.scope = "col";
      th.textContent = label;
      head.append(th);
    }
    const body = table.createTBody();
    for (const i of p.issues) {
      const tr = body.insertRow();
      tr.insertCell().textContent = String(i.row);
      tr.insertCell().textContent = i.id;
      tr.insertCell().textContent = i.message;
    }
    box.append(h, table);
    if (p.issues.length >= 500) {
      const more = document.createElement("p");
      more.textContent = t("moreIssues");
      box.append(more);
    }
    return box;
  }

  function link(href: string, text: string, primary = false): HTMLAnchorElement {
    const a = document.createElement("a");
    a.href = href;
    a.className = primary ? "button button-primary" : "button";
    a.textContent = text;
    return a;
  }

  function showCheck(p: Progress): void {
    bar.hidden = true;
    status.textContent = t("checkDone");
    result.textContent = "";
    result.append(countsTable(p));
    const todo = p.counts.created + p.counts.updated;
    const buttons = document.createElement("p");
    buttons.className = "uaip-sm-buttons";
    if (todo > 0) {
      const go = document.createElement("button");
      go.type = "button";
      go.className = "button button-primary";
      go.id = "uaip-sm-import-run";
      go.textContent = t("import").replace("%d", String(todo));
      go.addEventListener("click", async () => {
        go.disabled = true;
        result.textContent = "";
        const done = await loop("run");
        if (done) showRun(done);
      });
      buttons.append(go);
    } else {
      const none = document.createElement("span");
      none.textContent = t("nothing");
      buttons.append(none);
    }
    buttons.append(link(boot.mapUrl, t("changeCols")), link(boot.cancelUrl, t("cancel")));
    result.append(buttons);
    if (todo > 0 && p.counts.errors > 0) {
      const note = document.createElement("p");
      note.className = "description";
      note.textContent = t("skipNote");
      result.append(note);
    }
    result.append(issuesTable(p));
    document.getElementById("uaip-sm-import-run")?.focus();
  }

  function showRun(p: Progress): void {
    bar.hidden = true;
    status.textContent = t("runDone");
    result.textContent = "";
    result.append(countsTable(p));
    const buttons = document.createElement("p");
    buttons.className = "uaip-sm-buttons";
    buttons.append(link(boot.membersUrl, t("toMembers"), true), link(againUrl, t("importAgain")));
    result.append(buttons, issuesTable(p));
  }

  void (async () => {
    const checked = await loop("check");
    if (checked) showCheck(checked);
  })();
}

export {};
