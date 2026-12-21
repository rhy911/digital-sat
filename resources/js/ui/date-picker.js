const fmtShortDate = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
const fmtLongDate = new Intl.DateTimeFormat('en-US', { month: 'long', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
const fmtMonthYear = new Intl.DateTimeFormat('en-US', { month: 'long', year: 'numeric', timeZone: 'UTC' });
const utcDate = (year, month, day = 1) => new Date(Date.UTC(year, month - 1, day));

export function parseIsoDate(iso) {
    if (typeof iso !== 'string') return null;
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso.trim());
    if (!match) return null;
    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    if (month < 1 || month > 12 || day < 1 || day > 31) return null;
    const dt = new Date(Date.UTC(year, month - 1, day));
    if (
        dt.getUTCFullYear() !== year
        || dt.getUTCMonth() !== month - 1
        || dt.getUTCDate() !== day
    ) {
        return null;
    }
    return { year, month, day };
}

export function parseIsoDateTime(value) {
    if (typeof value !== 'string') return null;
    const match = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})/.exec(value.trim());
    if (!match) return null;
    const datePart = parseIsoDate(match[1]);
    if (!datePart) return null;
    const hour = Number(match[2]);
    const minute = Number(match[3]);
    if (hour < 0 || hour > 23 || minute < 0 || minute > 59) return null;
    return {
        ...datePart,
        date: match[1],
        hour: String(hour).padStart(2, '0'),
        minute: String(minute).padStart(2, '0'),
    };
}

export function toIsoDate(year, month, day) {
    return `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

export function formatDisplayDate(iso) {
    const p = parseIsoDate(iso);
    if (!p) return '';
    return fmtShortDate.format(utcDate(p.year, p.month, p.day));
}

export function formatDisplayDateTime(value) {
    const p = parseIsoDateTime(value);
    if (!p) return '';
    return `${fmtShortDate.format(utcDate(p.year, p.month, p.day))} · ${p.hour}:${p.minute}`;
}

export function daysInMonth(year, month) {
    return new Date(Date.UTC(year, month, 0)).getUTCDate();
}

export function shiftIsoDays(iso, deltaDays) {
    const p = parseIsoDate(iso);
    if (!p) return '';
    const dt = new Date(Date.UTC(p.year, p.month - 1, p.day + deltaDays));
    return toIsoDate(dt.getUTCFullYear(), dt.getUTCMonth() + 1, dt.getUTCDate());
}

export function shiftIsoMonths(iso, deltaMonths) {
    const p = parseIsoDate(iso);
    if (!p) return '';
    const total = (p.year * 12) + (p.month - 1) + deltaMonths;
    const year = Math.floor(total / 12);
    const month = (total % 12) + 1;
    const day = Math.min(p.day, daysInMonth(year, month));
    return toIsoDate(year, month, day);
}

export function buildCalendarGrid(year, month, { selected = '', today = '', min = '', max = '', highlightSet = new Set(), highlightLabel = 'Official SAT date' } = {}) {
    const firstWeekday = utcDate(year, month, 1).getUTCDay();
    const startIso = shiftIsoDays(toIsoDate(year, month, 1), -firstWeekday);
    const cells = [];

    for (let i = 0; i < 42; i++) {
        const iso = shiftIsoDays(startIso, i);
        const p = parseIsoDate(iso);
        const isHighlighted = highlightSet.has(iso);
        const disabled = Boolean((min && iso < min) || (max && iso > max));
        cells.push({
            iso,
            day: p.day,
            inMonth: p.year === year && p.month === month,
            isSelected: iso === selected,
            isToday: iso === today,
            isHighlighted,
            disabled,
            ariaLabel: `${fmtLongDate.format(utcDate(p.year, p.month, p.day))}${isHighlighted ? `, ${highlightLabel}` : ''}`,
        });
    }

    return cells;
}

function localTodayIso() {
    const now = new Date();
    return toIsoDate(now.getFullYear(), now.getMonth() + 1, now.getDate());
}

function parseTimePair(str, fallback = ['08', '00']) {
    if (typeof str !== 'string') return fallback;
    const m = /^(\d{2}):(\d{2})$/.exec(str.trim());
    if (!m) return fallback;
    const h = Number(m[1]);
    const min = Number(m[2]);
    if (h < 0 || h > 23 || min < 0 || min > 59) return fallback;
    return [m[1], m[2]];
}

export function computePopoverPosition(triggerRect, popoverSize, viewport, { align = 'start', gap = 6, margin = 8 } = {}) {
    const maxW = Math.max(200, viewport.width - margin * 2);
    const width = Math.min(popoverSize.width || 304, maxW);
    const height = popoverSize.height || 320;
    const rawLeft = align === 'end' ? triggerRect.right - width : triggerRect.left;
    const left = Math.round(Math.min(Math.max(margin, rawLeft), Math.max(margin, viewport.width - width - margin)));
    const spaceBelow = viewport.height - triggerRect.bottom - margin;
    const spaceAbove = triggerRect.top - margin;
    const placeBelow = spaceBelow >= height + gap || spaceBelow >= spaceAbove;
    const rawTop = placeBelow
        ? Math.min(triggerRect.bottom + gap, viewport.height - height - margin)
        : Math.max(margin, triggerRect.top - height - gap);
    const top = Math.round(Math.max(margin, rawTop));
    const maxHeight = Math.max(200, Math.round(viewport.height - margin * 2));
    return { top, left, maxHeight };
}

export function createDatePicker({
    value = '',
    min = '',
    max = '',
    highlightDates = [],
    highlightLabel = 'Official SAT date',
    placeholder = 'Select date…',
    todayIso = null,
    enableTime = false,
    defaultTime = '08:00',
    popoverId = '',
    align = 'start',
} = {}) {
    const resolvedToday = parseIsoDate(todayIso) ? todayIso : localTodayIso();
    const [defHour, defMin] = parseTimePair(defaultTime);
    const parsedInitialDt = enableTime ? parseIsoDateTime(value) : null;
    const parsedInitialDate = enableTime ? parsedInitialDt : parseIsoDate(value);
    const cleanInitial = enableTime
        ? (parsedInitialDt ? `${parsedInitialDt.date}T${parsedInitialDt.hour}:${parsedInitialDt.minute}` : '')
        : (parsedInitialDate ? value.trim() : '');
    const cleanHighlights = Array.isArray(highlightDates) ? highlightDates.filter(d => parseIsoDate(d)) : [];
    const highlightSet = new Set(cleanHighlights);

    const anchorDate = () => {
        if (parsedInitialDt) return parsedInitialDt.date;
        if (parseIsoDate(cleanInitial)) return cleanInitial;
        const nextSat = cleanHighlights.find(d => d >= resolvedToday && (!min || d >= min) && (!max || d <= max));
        if (nextSat) return nextSat;
        if (parseIsoDate(min) && min > resolvedToday) return min;
        return resolvedToday;
    };

    const initialAnchor = parseIsoDate(anchorDate());

    return {
        value: cleanInitial,
        min: parseIsoDate(min) ? min : '',
        max: parseIsoDate(max) ? max : '',
        placeholder,
        todayIso: resolvedToday,
        enableTime: Boolean(enableTime),
        hour: parsedInitialDt ? parsedInitialDt.hour : defHour,
        minute: parsedInitialDt ? parsedInitialDt.minute : defMin,
        highlightSet,
        highlightLabel,
        viewYear: initialAnchor.year,
        viewMonth: initialAnchor.month,
        focusedIso: '',
        open: false,
        popoverId,
        align,
        popoverStyle: '',
        _repositionHandler: null,

        popoverEl() {
            return this.popoverId && typeof document !== 'undefined' ? document.getElementById(this.popoverId) : null;
        },

        reposition() {
            if (!this.open || !this.$refs?.trigger || typeof window === 'undefined') return;
            const triggerRect = this.$refs.trigger.getBoundingClientRect();
            if (triggerRect.bottom < 0 || triggerRect.top > window.innerHeight) {
                this.close(false);
                return;
            }
            const pop = this.popoverEl();
            const width = pop?.offsetWidth || 304;
            const height = pop?.offsetHeight || (this.enableTime ? 380 : 320);
            const pos = computePopoverPosition(
                triggerRect,
                { width, height },
                { width: window.innerWidth, height: window.innerHeight },
                { align: this.align },
            );
            this.popoverStyle = `top:${pos.top}px;left:${pos.left}px;max-height:${pos.maxHeight}px;`;
        },

        bindViewportListeners() {
            if (typeof window === 'undefined' || this._repositionHandler) return;
            this._repositionHandler = () => this.reposition();
            window.addEventListener('scroll', this._repositionHandler, { capture: true, passive: true });
            window.addEventListener('resize', this._repositionHandler, { passive: true });
        },

        unbindViewportListeners() {
            if (typeof window === 'undefined' || !this._repositionHandler) return;
            window.removeEventListener('scroll', this._repositionHandler, { capture: true });
            window.removeEventListener('resize', this._repositionHandler);
            this._repositionHandler = null;
        },

        destroy() {
            this.unbindViewportListeners();
        },

        handleOutsidePointer(event) {
            if (!this.open) return;
            if (this.$el?.contains(event.target) || this.popoverEl()?.contains(event.target)) return;
            this.close(false);
        },

        get selectedDate() {
            if (!this.value) return '';
            if (this.enableTime) return parseIsoDateTime(this.value)?.date || '';
            return parseIsoDate(this.value) ? this.value : '';
        },

        get hours() {
            return Array.from({ length: 24 }, (_, i) => String(i).padStart(2, '0'));
        },

        get minutes() {
            const list = Array.from({ length: 12 }, (_, i) => String(i * 5).padStart(2, '0'));
            if (this.minute && !list.includes(this.minute)) {
                list.push(this.minute);
                list.sort();
            }
            return list;
        },

        get displayLabel() {
            return (this.enableTime ? formatDisplayDateTime(this.value) : formatDisplayDate(this.value)) || this.placeholder;
        },

        get monthLabel() {
            return fmtMonthYear.format(utcDate(this.viewYear, this.viewMonth, 1));
        },

        get cells() {
            return buildCalendarGrid(this.viewYear, this.viewMonth, {
                selected: this.selectedDate,
                today: this.todayIso,
                min: this.min,
                max: this.max,
                highlightSet: this.highlightSet,
                highlightLabel: this.highlightLabel,
            });
        },

        get weeks() {
            const list = this.cells;
            return Array.from({ length: 6 }, (_, i) => list.slice(i * 7, i * 7 + 7));
        },

        get canSelectToday() {
            return !this.isDisabled(this.todayIso);
        },

        get canPrevMonth() {
            if (!this.min) return true;
            const prev = parseIsoDate(shiftIsoMonths(toIsoDate(this.viewYear, this.viewMonth, 1), -1));
            return toIsoDate(prev.year, prev.month, daysInMonth(prev.year, prev.month)) >= this.min;
        },

        get canNextMonth() {
            return !this.max || shiftIsoMonths(toIsoDate(this.viewYear, this.viewMonth, 1), 1) <= this.max;
        },

        isDisabled(iso) {
            return Boolean((this.min && iso < this.min) || (this.max && iso > this.max));
        },

        syncMin(nextMin) {
            const normalized = typeof nextMin === 'string' && parseIsoDate(nextMin) ? nextMin.trim() : '';
            this.min = normalized;
        },

        syncValue(next) {
            if (this.enableTime) {
                const p = typeof next === 'string' ? parseIsoDateTime(next) : null;
                const normalized = p ? `${p.date}T${p.hour}:${p.minute}` : '';
                if (normalized === this.value) return;
                this.value = normalized;
                if (p) {
                    this.hour = p.hour;
                    this.minute = p.minute;
                    this.viewYear = p.year;
                    this.viewMonth = p.month;
                }
                return;
            }
            const normalized = typeof next === 'string' && parseIsoDate(next) ? next.trim() : '';
            if (normalized === this.value) return;
            this.value = normalized;
            if (normalized) {
                const p = parseIsoDate(normalized);
                this.viewYear = p.year;
                this.viewMonth = p.month;
            }
        },

        focusDay(iso) {
            if (!parseIsoDate(iso)) return;
            this.focusedIso = iso;
            this.$nextTick?.(() => {
                (this.popoverEl() || this.$el)?.querySelector(`[data-date="${iso}"]`)?.focus({ preventScroll: true });
            });
        },

        toggle() {
            if (this.open) {
                this.close(false);
                return;
            }
            const current = this.selectedDate;
            const target = current
                ? current
                : (this.cells.find(c => c.inMonth && !c.disabled)?.iso || toIsoDate(this.viewYear, this.viewMonth, 1));
            const p = parseIsoDate(target);
            this.viewYear = p.year;
            this.viewMonth = p.month;
            this.open = true;
            this.focusedIso = target;
            this.bindViewportListeners();
            this.$nextTick?.(() => {
                this.reposition();
                this.focusDay(target);
            });
        },

        close(restoreFocus = false) {
            this.open = false;
            this.unbindViewportListeners();
            if (restoreFocus) {
                this.$nextTick?.(() => this.$refs?.trigger?.focus({ preventScroll: true }));
            }
        },

        shiftViewMonth(delta) {
            const next = parseIsoDate(shiftIsoMonths(toIsoDate(this.viewYear, this.viewMonth, 1), delta));
            this.viewYear = next.year;
            this.viewMonth = next.month;
        },

        prevMonth() {
            if (this.canPrevMonth) this.shiftViewMonth(-1);
        },

        nextMonth() {
            if (this.canNextMonth) this.shiftViewMonth(1);
        },

        commit(nextVal, closeAfter = true) {
            this.value = nextVal;
            if (closeAfter) {
                this.close(true);
            }
            this.$dispatch?.('date-selected', { value: nextVal });
            if (this.$refs?.input) {
                this.$refs.input.value = nextVal;
                this.$refs.input.dispatchEvent(new Event('change', { bubbles: true }));
            }
        },

        selectDate(iso) {
            if (!parseIsoDate(iso) || this.isDisabled(iso)) return;
            if (this.enableTime) {
                this.commit(`${iso}T${this.hour}:${this.minute}`, false);
                return;
            }
            this.commit(iso, true);
        },

        updateTime() {
            if (!this.enableTime) return;
            const dateIso = this.selectedDate || (!this.isDisabled(this.todayIso) ? this.todayIso : '');
            if (!dateIso) return;
            const p = parseIsoDate(dateIso);
            this.viewYear = p.year;
            this.viewMonth = p.month;
            this.commit(`${dateIso}T${this.hour}:${this.minute}`, false);
        },

        selectToday() {
            if (this.isDisabled(this.todayIso)) return;
            if (this.enableTime) {
                const now = new Date();
                const roundedMin = Math.min(55, Math.round(now.getMinutes() / 5) * 5);
                this.hour = String(now.getHours()).padStart(2, '0');
                this.minute = String(roundedMin).padStart(2, '0');
                this.commit(`${this.todayIso}T${this.hour}:${this.minute}`, true);
                return;
            }
            this.commit(this.todayIso, true);
        },

        clear() {
            this.commit('', true);
        },

        onGridKeydown(event) {
            const key = event.key;
            if (!this.focusedIso) return;

            if (key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                this.close(true);
                return;
            }

            if (key === 'Enter' || key === ' ') {
                event.preventDefault();
                this.selectDate(this.focusedIso);
                return;
            }

            const dayDeltas = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
            let nextIso = null;
            if (key in dayDeltas) {
                nextIso = shiftIsoDays(this.focusedIso, dayDeltas[key]);
            } else if (key === 'Home' || key === 'End') {
                const p = parseIsoDate(this.focusedIso);
                const wd = utcDate(p.year, p.month, p.day).getUTCDay();
                nextIso = shiftIsoDays(this.focusedIso, key === 'Home' ? -wd : 6 - wd);
            } else if (key === 'PageUp' || key === 'PageDown') {
                nextIso = shiftIsoMonths(this.focusedIso, key === 'PageUp' ? -1 : 1);
            }

            if (!nextIso) return;
            event.preventDefault();

            if (this.min && nextIso < this.min) nextIso = this.min;
            if (this.max && nextIso > this.max) nextIso = this.max;

            const p = parseIsoDate(nextIso);
            this.viewYear = p.year;
            this.viewMonth = p.month;
            this.focusDay(nextIso);
        },
    };
}
