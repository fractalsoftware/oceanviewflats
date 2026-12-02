import { createPageConfigStore } from "../page-config-store";

const store = createPageConfigStore();

window.getPageConfig = store.getPageConfig;
window.t = store.t;
