@props([
    'id',
    'name' => null,
    'value' => '',
    'min' => '',
    'max' => '',
    'placeholder' => 'Select date…',
    'highlightDates' => [],
    'highlightLabel' => 'Official SAT date',
    'model' => null,
    'onSelect' => null,
    'disabledExpr' => null,
    'invalidExpr' => null,
    'describedBy' => null,
    'align' => 'start',
    'showClear' => false,
    'enableTime' => false,
    'defaultTime' => '08:00',
    'minExpr' => null,
])
@php
    $initialDisplay = '';
    if (is_string($value)) {
        if ($enableTime && preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/', $value, $m)) {
            $initialDisplay = \Illuminate\Support\Carbon::createFromFormat('Y-m-d H:i', $m[1].' '.$m[2])->format('M j, Y · H:i');
        } elseif (! $enableTime && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $initialDisplay = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $value)->format('M j, Y');
        }
    }
@endphp
<div class="ds-datepicker"
    x-data="dsDatePicker(@js([
        'value' => (string) $value,
        'min' => (string) $min,
        'max' => (string) $max,
        'highlightDates' => array_values($highlightDates),
        'highlightLabel' => (string) $highlightLabel,
        'placeholder' => $placeholder,
        'enableTime' => (bool) $enableTime,
        'defaultTime' => (string) $defaultTime,
        'popoverId' => $id.'-popover',
        'align' => (string) $align,
    ]))"
    @if($model) x-effect="syncValue({{ $model }})" @endif
    @if($minExpr) x-effect="syncMin({{ $minExpr }})" @endif
    @if($onSelect) @date-selected="{{ $onSelect }}" @endif
    @keydown.escape.window="if (open) { $event.preventDefault(); close(true); }"
    @close-modal.window="if (open) close(false)"
    @pointerdown.window="handleOutsidePointer($event)">
    @if($name)
        <input x-ref="input" type="hidden" name="{{ $name }}" :value="value"
            @if($disabledExpr) :disabled="{{ $disabledExpr }}" @endif>
    @endif
    <button
        id="{{ $id }}"
        x-ref="trigger"
        type="button"
        class="ds-datepicker__trigger"
        aria-haspopup="dialog"
        :aria-expanded="open ? 'true' : 'false'"
        aria-controls="{{ $id }}-popover"
        @if($disabledExpr) :disabled="{{ $disabledExpr }}" @endif
        @if($invalidExpr) :aria-invalid="{{ $invalidExpr }} ? 'true' : 'false'" @endif
        @if($describedBy) aria-describedby="{{ $describedBy }}" @endif
        @click="toggle()">
        <span class="ds-datepicker__value" :class="{ 'is-placeholder': !value }" x-text="displayLabel">{{ $initialDisplay !== '' ? $initialDisplay : $placeholder }}</span>
        <x-ui.icon name="calendar" class="ds-datepicker__icon" aria-hidden="true" />
    </button>

    <template x-teleport="body">
        <div id="{{ $id }}-popover"
            role="dialog"
            aria-modal="false"
            data-ds-floating
            :data-ds-floating-open="open ? 'true' : null"
            :aria-label="monthLabel"
            :style="popoverStyle"
            class="ds-datepicker__popover"
            x-show="open"
            x-cloak
            x-transition.opacity.duration.150ms>
        <div class="ds-datepicker__head">
            <button type="button" class="ds-datepicker__nav" :disabled="!canPrevMonth" aria-label="Previous month" @click="prevMonth()">
                <x-ui.icon name="chevron-left" class="w-4 h-4" aria-hidden="true" />
            </button>
            <strong class="ds-datepicker__month" x-text="monthLabel" aria-live="polite"></strong>
            <button type="button" class="ds-datepicker__nav" :disabled="!canNextMonth" aria-label="Next month" @click="nextMonth()">
                <x-ui.icon name="chevron-right" class="w-4 h-4" aria-hidden="true" />
            </button>
        </div>

        <div class="ds-datepicker__weekdays" aria-hidden="true">
            <span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
        </div>

        <div class="ds-datepicker__grid" role="grid" :aria-label="monthLabel" @keydown="onGridKeydown($event)">
            <template x-for="(week, wi) in weeks" :key="wi">
                <div class="ds-datepicker__row" role="row">
                    <template x-for="cell in week" :key="cell.iso">
                        <div role="gridcell" :aria-selected="cell.isSelected ? 'true' : 'false'">
                            <button type="button"
                                class="ds-datepicker__day"
                                :data-date="cell.iso"
                                :class="{
                                    'is-outside': !cell.inMonth,
                                    'is-selected': cell.isSelected,
                                    'is-today': cell.isToday,
                                    'is-highlighted': cell.isHighlighted,
                                }"
                                :disabled="cell.disabled"
                                :aria-pressed="cell.isSelected ? 'true' : 'false'"
                                :aria-current="cell.isToday ? 'date' : null"
                                :aria-label="cell.ariaLabel"
                                :title="cell.isHighlighted ? @js($highlightLabel) : null"
                                :tabindex="focusedIso === cell.iso ? 0 : -1"
                                @click="selectDate(cell.iso)"
                                x-text="cell.day"></button>
                        </div>
                    </template>
                </div>
            </template>
        </div>

        @if($enableTime)
            <div class="ds-datepicker__time">
                <span class="ds-datepicker__time-label">
                    <x-ui.icon name="clock" class="w-3.5 h-3.5" aria-hidden="true" />
                    <span>Time</span>
                </span>
                <div class="ds-datepicker__time-inputs">
                    <select class="ds-datepicker__time-select" aria-label="Hour" x-model="hour" @change="updateTime()">
                        <template x-for="h in hours" :key="h">
                            <option :value="h" x-text="h"></option>
                        </template>
                    </select>
                    <span class="ds-datepicker__time-sep" aria-hidden="true">:</span>
                    <select class="ds-datepicker__time-select" aria-label="Minute" x-model="minute" @change="updateTime()">
                        <template x-for="m in minutes" :key="m">
                            <option :value="m" x-text="m"></option>
                        </template>
                    </select>
                </div>
            </div>
        @endif

        <div class="ds-datepicker__foot">
            @if(count($highlightDates) > 0)
                <span class="ds-datepicker__legend">
                    <span class="ds-datepicker__legend-dot" aria-hidden="true"></span>
                    <span>{{ $highlightLabel }}</span>
                </span>
            @endif
            <div class="ds-datepicker__actions">
                <button type="button" class="ds-datepicker__action" x-show="canSelectToday" @click="selectToday()">Today</button>
                @if($showClear)
                    <button type="button" class="ds-datepicker__action" x-show="value !== ''" @click="clear()">Clear</button>
                @endif
                @if($enableTime)
                    <button type="button" class="ds-datepicker__done" @click="close(true)">Done</button>
                @endif
            </div>
        </div>
        </div>
    </template>
</div>
