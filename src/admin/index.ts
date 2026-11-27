// Add / Edit member screen: shows only the fields of the chosen membership type, offers
// the type's next membership ID, and moves focus to the error list after a failed save.

const typeSelect = document.getElementById("uaip-sm-type") as HTMLSelectElement | null;
const memberNo = document.getElementById("uaip-sm-member_no") as HTMLInputElement | null;
const suggestBtn = document.getElementById("uaip-sm-suggest") as HTMLButtonElement | null;
const isNew = (document.querySelector<HTMLInputElement>('input[name="member_id"]')?.value ?? "0") === "0";

function applyType(): void {
  if (!typeSelect) return;
  const type = typeSelect.value;
  let companyTypes: string[] = [];
  try {
    companyTypes = JSON.parse(typeSelect.dataset.companyTypes || "[]");
  } catch {
    companyTypes = [];
  }
  // A company record keeps company fields only; staff personal fields live on staff logins.
  const isCompany = isNew && companyTypes.includes(type);
  document.querySelectorAll<HTMLElement>(".uaip-sm-member-form [data-types]").forEach((node) => {
    const types = (node.dataset.types || "").split(" ").filter(Boolean);
    node.hidden = (types.length > 0 && !types.includes(type)) || (isCompany && node.dataset.scope === "person");
  });
  document.querySelectorAll<HTMLElement>("[data-hide-company]").forEach((node) => {
    node.hidden = isCompany;
  });
  updateSuggestion();
}

function updateSuggestion(): void {
  if (!typeSelect || !memberNo || !suggestBtn) return;
  let map: Record<string, string> = {};
  try {
    map = JSON.parse(typeSelect.dataset.suggest || "{}");
  } catch {
    map = {};
  }
  const next = map[typeSelect.value] || "";
  suggestBtn.hidden = !next || !isNew || memberNo.disabled;
  suggestBtn.dataset.next = next;
  suggestBtn.title = next;
  memberNo.placeholder = isNew ? next : "";
}

typeSelect?.addEventListener("change", applyType);
suggestBtn?.addEventListener("click", () => {
  if (memberNo && suggestBtn.dataset.next) {
    memberNo.value = suggestBtn.dataset.next;
    memberNo.focus();
  }
});
applyType();

// After load: WordPress moves notices below the heading on DOM ready, which drops focus.
window.addEventListener("load", () => document.getElementById("uaip-sm-errors")?.focus());

export {};
