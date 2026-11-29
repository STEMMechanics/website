window.smBackgroundRunNotice = (element) => ({
    runs: [],
    knownStatuses: {},
    collapsedRunIds: [],
    dismissedRunIds: [],
    dismissingRunIds: [],
    focusedRunId: null,
    lastRenderedRunId: null,
    timer: null,
    refreshing: false,
    listRefreshQueue: [],
    listRefreshInProgress: false,
    fileBackupBusy: false,
    preparingZipIds: [],
    collapsedStorageKey: 'sm:background-run-notice:collapsed:v1',

    init() {
        this.loadCollapsedRuns();
        this.installPositioning();
        window.addEventListener('sm:server-backup-run-queued', (event) => {
            if (!event.detail?.id) return;
            this.acceptRun(event.detail, true);
            this.refresh();
        });
        this.refresh();
    },

    installPositioning() {
        this.positionFrame = 0;
        this.schedulePosition = () => {
            if (this.positionFrame) return;
            this.positionFrame = window.requestAnimationFrame(() => {
                this.positionFrame = 0;
                const navbar = document.querySelector('[data-site-navbar]');
                const navbarBottom = navbar?.getBoundingClientRect().bottom || 0;
                let top = navbarBottom > 0 ? Math.ceil(navbarBottom + 12) : 16;

                if (document.body.classList.contains('swal2-toast-shown')) {
                    const toastSelector = [
                        '.swal2-container.swal2-top .swal2-popup',
                        '.swal2-container.swal2-top-end .swal2-popup',
                        '.swal2-container.swal2-top-right .swal2-popup',
                        '.swal2-container.swal2-top-start .swal2-popup',
                        '.swal2-container.swal2-top-left .swal2-popup',
                    ].join(',');
                    const toastBottom = [...document.querySelectorAll(toastSelector)]
                        .reduce((bottom, toast) => {
                            const rect = toast.getBoundingClientRect();
                            return rect.height > 0 ? Math.max(bottom, rect.bottom) : bottom;
                        }, 0);
                    if (toastBottom > 0) top = Math.max(top, Math.ceil(toastBottom + 12));
                }

                const noticeCard = element.querySelector('[data-background-run-card]');
                const hiddenTab = element.querySelector('[data-background-run-hidden-tab]');
                if (noticeCard && hiddenTab && window.getComputedStyle(hiddenTab).display !== 'none') {
                    const cardRect = noticeCard.getBoundingClientRect();
                    const tabRect = hiddenTab.getBoundingClientRect();
                    const overlapsHorizontally = cardRect.left < tabRect.right && cardRect.right > tabRect.left;
                    const tabClearance = Math.ceil(tabRect.bottom + 12);
                    if (overlapsHorizontally && top < tabClearance) top = tabClearance;
                }

                element.style.setProperty('--sm-background-run-top', `${top}px`);
            });
        };

        this.onPositionScroll = this.schedulePosition;
        window.addEventListener('scroll', this.onPositionScroll, { passive: true });
        window.addEventListener('resize', this.onPositionScroll, { passive: true });
        this.toastObserver = new MutationObserver(this.schedulePosition);
        this.toastObserver.observe(document.body, { childList: true });
        this.bodyObserver = new MutationObserver(this.schedulePosition);
        this.bodyObserver.observe(document.body, { attributes: true, attributeFilter: ['class'] });
        this.schedulePosition();
    },

    destroy() {
        window.removeEventListener('scroll', this.onPositionScroll);
        window.removeEventListener('resize', this.onPositionScroll);
        this.toastObserver?.disconnect();
        this.bodyObserver?.disconnect();
        window.cancelAnimationFrame(this.positionFrame);
        window.clearTimeout(this.timer);
    },

    loadCollapsedRuns() {
        try {
            const stored = JSON.parse(window.sessionStorage.getItem(this.collapsedStorageKey) || '[]');
            this.collapsedRunIds = Array.isArray(stored) ? stored.map(String) : [];
        } catch (error) {
            this.collapsedRunIds = [];
        }
    },

    saveCollapsedRuns() {
        try {
            window.sessionStorage.setItem(this.collapsedStorageKey, JSON.stringify(this.collapsedRunIds));
        } catch (error) {
            // Hiding still works for the current page if session storage is unavailable.
        }
    },

    hasNotice() {
        return this.visibleRuns().length > 0 || this.hiddenRuns().length > 0;
    },

    visibleRuns() {
        return this.runs.filter((run) => !this.collapsedRunIds.includes(String(run.id)));
    },

    hiddenRuns() {
        return this.runs.filter((run) => this.collapsedRunIds.includes(String(run.id)));
    },

    currentRun() {
        const visible = this.visibleRuns();
        const focused = visible.find((run) => String(run.id) === String(this.focusedRunId));
        return focused || visible.find((run) => !run.finished) || visible[0] || null;
    },

    otherRuns() {
        const current = this.currentRun();
        return this.visibleRuns().filter((run) => run.id !== current?.id);
    },

    hiddenActiveCount() {
        return this.hiddenRuns().filter((run) => !run.finished).length;
    },

    hiddenSummary() {
        const hidden = this.hiddenRuns();
        const activeCount = this.hiddenActiveCount();
        const count = hidden.length;
        const tasks = `${count} hidden background task${count === 1 ? '' : 's'}`;
        return activeCount > 0 ? `${tasks} · ${activeCount} still running` : `${tasks} complete`;
    },

    operationLabel(type) {
        return ({
            database: 'Database backup',
            files: 'Full file backup',
            inspection: 'Preparing backup contents',
            backup_archive: 'Preparing ZIP download',
            file_import: 'Validating file backup',
            media_archive: 'Preparing media ZIP',
            finance_archive: 'Preparing finance ZIP',
        })[type] || 'Background operation';
    },

    downloadLabel(run) {
        return run?.download_name ? `Download ${run.download_name}` : 'Download ZIP';
    },

    notificationTitle(run) {
        const operation = this.operationLabel(run?.type);
        const context = String(run?.context || '').trim();
        if (!context || ['Full snapshot of site files', 'Database snapshot'].includes(context)) return operation;
        return `${operation} · ${context}`;
    },

    otherRunSummary(run) {
        if (run.finished) {
            return run.status === 'failed'
                ? (run.error_message || 'The operation failed.')
                : (run.message || 'The operation is complete.');
        }
        const progress = Math.max(0, Math.min(100, Number(run.progress) || 0));
        const message = run.message || 'Working in the background…';
        const progressSuffix = `· ${progress}%`;
        return progress > 0 && !message.endsWith(progressSuffix) ? `${message} · ${progress}%` : message;
    },

    runProgressStyle(run) {
        const progress = Number(run?.progress || 0);
        const width = Math.max(0, Math.min(100, Number.isFinite(progress) ? progress : 0));
        return `width: ${width}%`;
    },

    renderRun(run) {
        if (!run) {
            this.lastRenderedRunId = null;
            return;
        }
        const title = element.querySelector('[data-background-run-title]');
        const message = element.querySelector('[data-background-run-message]');
        if (title) {
            title.textContent = this.notificationTitle(run);
            title.title = title.textContent;
        }
        if (message) {
            message.textContent = run.finished
                ? (run.status === 'failed' ? (run.error_message || 'The operation failed.') : (run.message || 'The operation is complete.'))
                : (run.message || 'Working in the background…');
            message.title = message.textContent;
        }

        if (this.lastRenderedRunId !== run.id) {
            const card = element.querySelector('[data-background-run-card]');
            if (card) {
                card.classList.remove('sm-background-run-enter');
                void card.offsetWidth;
                card.classList.add('sm-background-run-enter');
            }
            this.lastRenderedRunId = run.id;
        }
    },

    progressStyle() {
        return this.runProgressStyle(this.currentRun());
    },

    collapseAllProgress() {
        const activeIds = this.visibleRuns()
            .filter((run) => !run.finished)
            .map((run) => String(run.id));
        if (activeIds.length === 0) return;
        this.collapsedRunIds = [...new Set([...this.collapsedRunIds, ...activeIds])];
        if (activeIds.includes(String(this.focusedRunId))) this.focusedRunId = null;
        this.saveCollapsedRuns();
        this.renderRun(this.currentRun());
        this.schedulePosition?.();
    },

    isPreparingZip(id) {
        return this.preparingZipIds.includes(String(id));
    },

    async prepareZip(id) {
        const run = this.runs.find((item) => String(item.id) === String(id));
        if (!run?.archive_prepare_url || this.isPreparingZip(id)) return;
        const runId = String(id);
        this.preparingZipIds.push(runId);
        try {
            const formData = new FormData();
            formData.set('return_url', run.return_url || window.location.href);
            const response = await fetch(run.archive_prepare_url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                credentials: 'same-origin',
                body: formData,
            });
            const payload = await response.json();
            if (!response.ok || !payload.run) {
                window.SM?.notice?.('Could not prepare ZIP', payload.message || 'Unable to queue the ZIP download.', 'warning', { toast: true });
                return;
            }
            this.acceptRun(payload.run, true);
        } catch (error) {
            window.SM?.notice?.('Could not prepare ZIP', error?.message || 'Unable to queue the ZIP download.', 'danger', { toast: true });
        } finally {
            this.preparingZipIds = this.preparingZipIds.filter((item) => item !== runId);
        }
    },

    dismissRun(id) {
        const run = this.runs.find((item) => String(item.id) === String(id));
        if (!run) return;
        if (run.finished) {
            void this.acknowledge(run);
            return;
        }
        this.collapseAllProgress();
    },

    restoreHidden() {
        const hidden = this.hiddenRuns();
        this.collapsedRunIds = [];
        this.saveCollapsedRuns();
        this.focusedRunId = hidden.find((run) => !run.finished)?.id || hidden[0]?.id || null;
        this.renderRun(this.currentRun());
        this.schedulePosition?.();
    },

    acceptRun(run, focusNew = false) {
        if (this.dismissedRunIds.includes(String(run.id))) return;
        const previousStatus = this.knownStatuses[run.id];
        this.knownStatuses[run.id] = run.status;
        const index = this.runs.findIndex((item) => item.id === run.id);
        if (index === -1) this.runs.unshift(run);
        else this.runs.splice(index, 1, run);
        this.runs.sort((a, b) => {
            const activeOrder = Number(Boolean(a.finished)) - Number(Boolean(b.finished));
            return activeOrder || String(b.created_at || '').localeCompare(String(a.created_at || ''));
        });
        if (focusNew && index === -1) this.focusedRunId = run.id;

        this.renderRun(this.currentRun());
        window.dispatchEvent(new CustomEvent('sm:server-backup-run-updated', { detail: run }));

        if (index === -1 || (previousStatus && !['completed', 'failed'].includes(previousStatus) && run.finished)) {
            this.refreshRelatedLists(run);
        }
    },

    refreshRelatedLists(run) {
        if (['files', 'file_import', 'inspection', 'backup_archive'].includes(run.type)) {
            this.queueListRefresh('admin-server-file-backups');
        } else if (run.type === 'database') {
            this.queueListRefresh('admin-server-backups');
        }
    },

    queueListRefresh(name) {
        if (!window.SM?.refreshList || this.listRefreshQueue.includes(name)) return;
        this.listRefreshQueue.push(name);
        void this.drainListRefreshQueue();
    },

    async drainListRefreshQueue() {
        if (this.listRefreshInProgress) return;
        this.listRefreshInProgress = true;
        try {
            while (this.listRefreshQueue.length > 0) {
                const name = this.listRefreshQueue.shift();
                try {
                    await window.SM.refreshList(name);
                } catch (error) {
                    // A list that is not on the current page needs no refresh.
                }
            }
        } finally {
            this.listRefreshInProgress = false;
        }
    },

    async refresh() {
        if (this.refreshing) return;
        this.refreshing = true;
        try {
            const response = await fetch(element.dataset.statusUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (!response.ok) throw new Error('Unable to read background operation status.');
            const payload = await response.json();
            const returnedIds = new Set((payload.runs || []).map((run) => String(run.id)));
            (payload.runs || []).forEach((run) => this.acceptRun(run));
            this.runs = this.runs.filter((run) => returnedIds.has(String(run.id)));
            const retainedIds = new Set(this.runs.map((run) => String(run.id)));
            this.collapsedRunIds = this.collapsedRunIds.filter((id) => retainedIds.has(String(id)));
            this.saveCollapsedRuns();
            this.renderRun(this.currentRun());
            this.schedulePosition?.();
            const wasFileBackupBusy = this.fileBackupBusy;
            this.fileBackupBusy = Boolean(payload.file_backup_busy);
            if (wasFileBackupBusy !== this.fileBackupBusy) {
                window.dispatchEvent(new CustomEvent('sm:server-backup-system-state', { detail: { fileBackupBusy: this.fileBackupBusy } }));
                this.queueListRefresh('admin-server-file-backups');
            }
        } catch (error) {
            // Retry after a short pause; navigation and the operation continue normally.
        } finally {
            this.refreshing = false;
            window.clearTimeout(this.timer);
            this.timer = window.setTimeout(() => this.refresh(), this.runs.some((run) => !run.finished) ? 1800 : 5000);
        }
    },

    async acknowledge(run) {
        if (!run?.id || !run.finished) return;
        const runId = String(run.id);
        if (this.dismissedRunIds.includes(runId) || this.dismissingRunIds.includes(runId)) return false;
        const url = element.dataset.dismissUrl.replace('__RUN_ID__', encodeURIComponent(run.id));
        this.dismissingRunIds.push(runId);
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                credentials: 'same-origin',
            });
            if (!response.ok || response.redirected) throw new Error('The server did not confirm dismissal.');
            const payload = await response.json();
            if (!payload.dismissed) throw new Error('The server did not confirm dismissal.');

            this.dismissedRunIds.push(runId);
            this.runs = this.runs.filter((item) => item.id !== run.id);
            this.collapsedRunIds = this.collapsedRunIds.filter((id) => id !== runId);
            if (String(this.focusedRunId) === String(run.id)) this.focusedRunId = null;
            this.saveCollapsedRuns();
            this.renderRun(this.currentRun());
            this.schedulePosition?.();
            return true;
        } catch (error) {
            window.SM?.notice?.('Could not dismiss notification', error?.message || 'Try again in a moment.', 'warning', { toast: true });
            return false;
        } finally {
            this.dismissingRunIds = this.dismissingRunIds.filter((id) => id !== runId);
        }
    },

    async returnToPage(id = null) {
        const run = id ? this.runs.find((item) => String(item.id) === String(id)) : this.currentRun();
        if (!run?.finished) return;
        const target = new URL(run.return_url || '/admin/server/backups', window.location.href);
        if (!await this.acknowledge(run)) return;
        window.location.assign(target.origin === window.location.origin ? target.href : '/admin/server/backups');
    },

    dismiss() {
        const run = this.currentRun();
        if (run) this.dismissRun(run.id);
    },
});

window.SM.whenAlpineReady(() => Alpine.data('smBackgroundRunNotice', window.smBackgroundRunNotice));
