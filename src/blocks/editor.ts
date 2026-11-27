// Editor side of the Member Portal and Member Login blocks. Both are rendered on the server;
// in the editor they show a simple placeholder, because the real content depends on who is
// logged in.

// eslint-disable-next-line @typescript-eslint/no-explicit-any
declare const wp: any;

const { registerBlockType } = wp.blocks;
const { createElement: h } = wp.element;
const { useBlockProps } = wp.blockEditor;
const { __ } = wp.i18n;

const blocks: [string, () => string, () => string][] = [
  [
    "uaip-simple-membership/portal",
    () => __("Member Portal", "uaip-simple-membership"),
    () => __("Logged-in members see their membership here; visitors see the login form.", "uaip-simple-membership"),
  ],
  [
    "uaip-simple-membership/login",
    () => __("Member Login", "uaip-simple-membership"),
    () => __("A login form for members.", "uaip-simple-membership"),
  ],
];

for (const [name, title, text] of blocks) {
  registerBlockType(name, {
    edit: function Edit() {
      return h("div", useBlockProps({ className: "uaip-sm-block-placeholder" }), h("strong", null, title()), h("p", null, text()));
    },
    save: () => null,
  });
}
