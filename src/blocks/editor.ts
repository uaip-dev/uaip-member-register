// Editor side of the Member Portal and Member Login blocks. Both are rendered on the server;
// in the editor they show a simple placeholder, because the real content depends on who is
// logged in.

// eslint-disable-next-line @typescript-eslint/no-explicit-any
declare const wp: any;

const { registerBlockType } = wp.blocks;
const { createElement: h } = wp.element;
const { useBlockProps } = wp.blockEditor;
// Strings are passed to wp.i18n.__ directly (not a local alias), so the minified file still
// shows the calls to the translation tools.

const blocks: [string, () => string, () => string][] = [
  [
    "uaip-simple-membership/portal",
    () => wp.i18n.__("Member Portal", "uaip-simple-membership"),
    () => wp.i18n.__("Logged-in members see their membership here; visitors see the login form.", "uaip-simple-membership"),
  ],
  [
    "uaip-simple-membership/login",
    () => wp.i18n.__("Member Login", "uaip-simple-membership"),
    () => wp.i18n.__("A login form for members.", "uaip-simple-membership"),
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
