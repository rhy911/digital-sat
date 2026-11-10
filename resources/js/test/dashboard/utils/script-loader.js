import { ensureMathRuntime } from '../../../question-renderer.js';
import TomSelect from 'tom-select';
import { TabulatorFull as Tabulator } from 'tabulator-tables';
import EasyMDE from 'easymde';
import 'tom-select/dist/css/tom-select.bootstrap5.min.css';
import 'easymde/dist/easymde.min.css';
import 'tabulator-tables/dist/css/tabulator_bootstrap5.min.css';

window.TomSelect = TomSelect;
window.Tabulator = Tabulator;
window.EasyMDE = EasyMDE;

export async function loadHeavyDependencies() {
    await ensureMathRuntime();
}
