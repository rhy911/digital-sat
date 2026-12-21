<div x-show="activeTab === 'recycle-bin'" id="recycle-bin" role="tabpanel" aria-labelledby="recycle-bin-tab"
    :aria-hidden="activeTab === 'recycle-bin' ? 'false' : 'true'" :class="{ 'active': activeTab === 'recycle-bin' }"
    class="tab-pane" style="display: none;">
    <div class="recycle-bin-page">
        <section class="recycle-bin-hero" aria-labelledby="recycleBinTitle">
            <div class="recycle-bin-hero-icon" aria-hidden="true">
                <x-ui.icon name="trash" class="h-6 w-6" />
            </div>
            <div class="min-w-0">
                <h2 id="recycleBinTitle">Recycle bin</h2>
                <p>Deleted content stays here for 7 days before the system permanently cleans it up.</p>
            </div>
            <button type="button" id="recycleBinRefresh" class="recycle-bin-refresh" aria-label="Refresh recycle bin" title="Refresh recycle bin">
                <x-ui.icon name="arrow-clockwise" class="h-4 w-4" />
                <span>Refresh</span>
            </button>
        </section>

        <div class="recycle-bin-note" role="note">
            <x-ui.icon name="info" class="h-4 w-4 shrink-0" />
            <span>Restoring a test also restores sections, modules, and questions that were deleted with it. Shared question-bank content is never removed with a clone.</span>
        </div>

        <div id="recycleBinBlockers" class="recycle-bin-blockers hidden" role="status" aria-live="polite">
            <x-ui.icon name="exclamation-triangle-fill" class="h-5 w-5 shrink-0 mt-0.5" />
            <div class="recycle-bin-blockers-body">
                <div class="recycle-bin-blockers-head">
                    <strong>Some items were kept</strong>
                    <button type="button" id="recycleBinDismissBlockers" class="recycle-bin-blockers-dismiss"
                        aria-label="Dismiss kept items notice" title="Dismiss">
                        <x-ui.icon name="x-lg" class="h-3.5 w-3.5" />
                    </button>
                </div>
                <ul id="recycleBinBlockerList" class="recycle-bin-blocker-list"></ul>
                <div id="recycleBinBlockerActions" class="recycle-bin-blocker-actions hidden">
                    <button type="button" id="recycleBinForceUnlinkAllBtn" class="recycle-bin-unlink-all-btn">
                        <x-ui.icon name="trash" class="h-3.5 w-3.5" />
                        <span>Unlink &amp; delete</span>
                    </button>
                    <small>Detaches deleted items from active draft sections/modules only. Active content stays intact.</small>
                </div>
            </div>
        </div>

        <section class="recycle-bin-panel" aria-labelledby="recycleBinItemsTitle">
            <div class="recycle-bin-panel-header">
                <div>
                    <h3 id="recycleBinItemsTitle">Deleted content</h3>
                    <p id="recycleBinCount" class="recycle-bin-count" aria-live="polite">Loading…</p>
                </div>
                <div class="recycle-bin-panel-actions">
                    <label id="recycleBinSelectAllWrap" class="hidden flex items-center gap-1.5 text-sm font-bold text-slate-600 cursor-pointer select-none mr-2">
                        <input type="checkbox" id="recycleBinSelectAll" class="w-4 h-4 text-brand border-slate-300 bg-white rounded cursor-pointer" aria-label="Select all deleted items">
                        <span>Select all</span>
                    </label>
                    <span class="recycle-bin-retention"><x-ui.icon name="clock" class="h-3.5 w-3.5" /> 7-day retention</span>
                    <button type="button" id="recycleBinClearAll" class="recycle-bin-danger-action" disabled>
                        <x-ui.icon name="trash" class="h-3.5 w-3.5" />
                        <span>Empty bin</span>
                    </button>
                </div>
            </div>

            <div id="recycleBinBatchBar"
                class="hidden px-5 py-3 bg-slate-900 text-white flex flex-wrap items-center justify-between gap-3 border-b border-slate-700">
                <div class="flex items-center gap-2 text-sm font-bold">
                    <span id="recycleBinSelectedCount">0</span> selected
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="recycleBinBatchRestoreBtn"
                        class="px-3 py-1.5 text-sm font-bold rounded-lg bg-brand hover:bg-brand-hover text-white cursor-pointer">
                        Restore Selected
                    </button>
                    <button type="button" id="recycleBinBatchDeleteBtn"
                        class="px-3 py-1.5 text-sm font-bold rounded-lg bg-rose-600 hover:bg-rose-500 text-white cursor-pointer">
                        Delete Forever
                    </button>
                    <button type="button" id="recycleBinBatchClearBtn"
                        class="px-2.5 py-1.5 text-sm font-semibold rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-300 cursor-pointer">
                        Clear
                    </button>
                </div>
            </div>

            <div id="recycleBinError" class="recycle-bin-state recycle-bin-error hidden" role="alert">
                <x-ui.icon name="alert-triangle" class="h-5 w-5 shrink-0" />
                <div>
                    <strong>Could not load the recycle bin.</strong>
                    <p>Check your connection and try again.</p>
                </div>
            </div>

            <div id="recycleBinLoading" class="recycle-bin-list" aria-label="Loading deleted content">
                @for ($i = 0; $i < 3; $i++)
                    <div class="recycle-bin-skeleton" aria-hidden="true">
                        <span></span><span></span><span></span>
                    </div>
                @endfor
            </div>

            <div id="recycleBinEmpty" class="recycle-bin-state recycle-bin-empty hidden">
                <div class="recycle-bin-empty-icon" aria-hidden="true"><x-ui.icon name="inbox" class="h-7 w-7" /></div>
                <h4>Your recycle bin is empty</h4>
                <p>Deleted tests and content will appear here while they are still recoverable.</p>
            </div>

            <div id="recycleBinList" class="recycle-bin-list hidden" aria-live="polite"></div>
        </section>
    </div>
</div>
