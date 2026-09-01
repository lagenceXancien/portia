'use strict';

import Alpine from 'alpinejs';
import {
    datePickerDateFromTimestamp,
    datePickerTimeFromDate,
    datePickerTimestamp,
    normalizeDatePickerTime,
} from './datepicker-utils';

Alpine.data('datepicker', (options = {}) => ({
    options: {
        value: null,
        min: null,
        max: null,
        locale: 'en-US',
        placeholder: null,
        withTime: false,
        timeLabel: 'Time',
        confirmLabel: 'OK',
    },

    showDatepicker: false,
    datepickerValue: '',

    month: '',
    year: '',
    no_of_days: [],
    blankdays: [],
    selectedDate: null,
    selectedTime: '09:00',

    init() {
        this.updateOptions(options);

        this.$root.addEventListener('options-updated', (e) => {
            this.updateOptions(e.detail);
        });
    },

    updateOptions(options) {
        this.options = { ...this.options, ...options };

        if (this.options.min && !(this.options.min instanceof Date)) {
            this.options.min = datePickerDateFromTimestamp(this.options.min);
        }

        if (this.options.max && !(this.options.max instanceof Date)) {
            this.options.max = datePickerDateFromTimestamp(this.options.max);
        }

        this.selectedDate = this.options.value
            ? datePickerDateFromTimestamp(this.options.value, this.options.withTime)
            : null;
        const calendarDate = this.selectedDate || new Date();
        this.month = calendarDate.getMonth();
        this.year = calendarDate.getFullYear();

        if (this.options.withTime) {
            this.selectedTime = datePickerTimeFromDate(this.selectedDate);
        }

        this.datepickerValue = this.selectedDate ? this.formatValue(this.selectedDate) : '';

        this.getNoOfDays();
    },

    handleFocusOut() {
        setTimeout(() => {
            const activeElement = document.activeElement;
            if (!this.$root.contains(activeElement) && !this.$refs.menu?.contains(activeElement)) {
                this.closeDatepicker();
            }
        }, 0);
    },

    openDatepicker() {
        this.showDatepicker = true;
        this.$nextTick(() => {
            this.positionDatepicker();
        });
    },

    closeDatepicker() {
        this.showDatepicker = false;
        this.resetDatepickerPosition();
    },

    handlePointerDown(event) {
        if (!this.showDatepicker) {
            return;
        }

        if (this.$root.contains(event.target) || this.$refs.menu?.contains(event.target)) {
            return;
        }

        this.closeDatepicker();
    },

    resetDatepickerPosition() {
        const menu = this.$refs.menu;

        if (!menu) {
            return;
        }

        menu.removeAttribute('style');
    },

    positionDatepicker() {
        const input = this.$refs.input;
        const menu = this.$refs.menu;

        if (!input || !menu) {
            return;
        }

        const inputRect = input.getBoundingClientRect();
        const gap = 8;
        const viewportPadding = 16;
        const maxViewportWidth = Math.max(0, window.innerWidth - (viewportPadding * 2));
        const menuWidth = Math.min(288, maxViewportWidth);
        const availableBelow = window.innerHeight - inputRect.bottom - gap - viewportPadding;
        const availableAbove = inputRect.top - gap - viewportPadding;
        const naturalHeight = menu.scrollHeight || menu.offsetHeight || 320;
        const openUp = availableBelow < naturalHeight && availableAbove > availableBelow;
        const availableHeight = Math.max(
            160,
            Math.min(naturalHeight, openUp ? availableAbove : availableBelow)
        );
        const preferredLeft = inputRect.left;
        const shiftedLeft = inputRect.right - menuWidth;
        const left = Math.min(
            Math.max(
                preferredLeft + menuWidth <= window.innerWidth - viewportPadding
                    ? preferredLeft
                    : shiftedLeft,
                viewportPadding
            ),
            Math.max(viewportPadding, window.innerWidth - viewportPadding - menuWidth)
        );
        const top = openUp
            ? Math.max(viewportPadding, inputRect.top - gap - availableHeight)
            : Math.min(inputRect.bottom + gap, window.innerHeight - viewportPadding - availableHeight);

        Object.assign(menu.style, {
            position: 'fixed',
            left: `${Math.round(left)}px`,
            top: `${Math.round(top)}px`,
            right: 'auto',
            bottom: 'auto',
            width: `${Math.round(menuWidth)}px`,
            maxHeight: `${Math.round(availableHeight)}px`,
            marginTop: '0',
            transform: 'none',
            zIndex: '1200',
        });
    },

    getMonthName(month) {
        const formatter = new Intl.DateTimeFormat(this.options.locale, { month: 'long' });
        const result = formatter.format(new Date(2024, month, 1));

        // Check if the result is not in M01 format
        if (!result.match(/^M\d{2}$/)) {
            return result;
        }

        // Ultimate fallback
        return new Intl.DateTimeFormat('en-US', { month: 'long' })
            .format(new Date(2024, month, 1));
    },

    getWeekDays() {
        const formatter = new Intl.DateTimeFormat(this.options.locale, { weekday: 'short' });

        return [...Array(7)].map((_, day) => {
            const result = formatter.format(new Date(2024, 0, day));

            // Check if the result is not in numeric format
            if (!result.match(/^\d+$/)) {
                return result;
            }

            // Fallback to English if we get numeric format
            return new Intl.DateTimeFormat('en-US', {
                weekday: 'short'
            }).format(new Date(2024, 0, day));
        });
    },

    isToday(date) {
        const today = new Date();
        const d = new Date(this.year, this.month, date);
        return today.toDateString() === d.toDateString();
    },

    isSelected(date) {
        if (!this.selectedDate) return false;
        const d = new Date(this.year, this.month, date);
        return this.selectedDate.toDateString() === d.toDateString();
    },

    isDisabled(date) {
        const d = new Date(this.year, this.month, date);

        if (this.options.min && d < this.options.min) return true;
        if (this.options.max && d > this.options.max) return true;

        return false;
    },

    selectDate(day) {
        // Create date in local timezone
        const localDate = new Date(this.year, this.month, day);

        if (this.isDisabled(day)) return;

        this.setValue(localDate);
        if (!this.options.withTime) {
            this.closeDatepicker();
        }
    },

    setValue(localDate) {
        const timestamp = datePickerTimestamp(
            localDate,
            this.options.withTime,
            this.selectedTime
        );
        if (timestamp === null) return;

        this.selectedDate = datePickerDateFromTimestamp(timestamp, this.options.withTime);
        this.options.value = timestamp;
        this.$root.parentElement.setValue(timestamp);
        this.datepickerValue = this.formatValue(this.selectedDate);
    },

    setTime(value) {
        this.selectedTime = normalizeDatePickerTime(value, this.selectedTime);
        if (this.selectedDate) {
            this.setValue(this.selectedDate);
        }
    },

    formatValue(localDate) {
        const format = {
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            ...(this.options.withTime ? { hour: '2-digit', minute: '2-digit' } : {}),
        };

        const formatter = new Intl.DateTimeFormat(this.options.locale, format);
        const result = formatter.format(localDate);
        return result.match(/M\d+/)
            ? new Intl.DateTimeFormat('en-US', format).format(localDate)
            : result;
    },

    clearValue() {
        this.options.value = null;
        this.selectedDate = null;
        this.selectedTime = '09:00';
        this.$root.parentElement.setValue(null);
        this.datepickerValue = '';
    },

    getNoOfDays() {
        let daysInMonth = new Date(this.year, this.month + 1, 0).getDate();

        // Get the day of week for the first day of the month (0 = Sunday, 6 = Saturday)
        let dayOfWeek = new Date(this.year, this.month, 1).getDay();

        // Create array for blank days
        let blankdaysArray = [];
        for (var i = 0; i < dayOfWeek; i++) {
            blankdaysArray.push(i);
        }

        // Create array for days in month
        let daysArray = [];
        for (var i = 1; i <= daysInMonth; i++) {
            daysArray.push(i);
        }

        this.blankdays = blankdaysArray;
        this.no_of_days = daysArray;
    },

    isFirstMonth() {
        if (!this.options.min) return false;
        return this.month === this.options.min.getMonth() &&
            this.year === this.options.min.getFullYear();
    },

    isLastMonth() {
        if (!this.options.max) return false;
        return this.month === this.options.max.getMonth() &&
            this.year === this.options.max.getFullYear();
    },

    previousMonth() {
        // Don't go before min date
        if (this.options.min) {
            const newDate = new Date(this.year, this.month - 1, 1);
            if (newDate < this.options.min) return;
        }

        if (this.month === 0) {
            this.month = 11;
            this.year--;
        } else {
            this.month--;
        }

        this.getNoOfDays();
    },

    nextMonth() {
        // Don't go after max date
        if (this.options.max) {
            const newDate = new Date(this.year, this.month + 1, 1);
            if (newDate > this.options.max) return;
        }

        if (this.month === 11) {
            this.month = 0;
            this.year++;
        } else {
            this.month++;
        }
        this.getNoOfDays();
    }
}))

export class DatePickerElement extends HTMLElement {
    options = {
        value: null,
        min: null,
        max: null,
        locale: 'en-US',
        placeholder: null,
        withTime: false,
        timeLabel: 'Time',
        confirmLabel: 'OK',
    };

    static observedAttributes = [
        'value',
        'data-value',

        'min',
        'data-min',

        'max',
        'data-max',

        'placeholder',
        'lang',
        'with-time',
        'time-label',
        'confirm-label'
    ];

    constructor() {
        super();
    }

    setValue(value) {
        this.options.value = value;

        this.dispatchEvent(new Event('change'));
    }

    getValue() {
        return this.options.value;
    }

    connectedCallback() {
        this.render();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (oldValue === newValue) return;
        this.options = { ...this.options, ...this.getOptions() };

        let el = this.querySelector('[data-datepicker-root]');
        if (el) {
            setTimeout(() => {
                el.dispatchEvent(
                    new CustomEvent('options-updated', { detail: this.options })
                );
            }, 100);
        }
    }

    getOptions() {
        return {
            value: this.getAttribute('value') || this.getAttribute('data-value') || null,
            min: this.getAttribute('min') || this.getAttribute('data-min') || null,
            max: this.getAttribute('max') || this.getAttribute('data-max') || null,
            locale: this.getAttribute('lang') || document.documentElement.lang || 'en',
            placeholder: this.getAttribute('placeholder') || null,
            withTime: this.hasAttribute('with-time'),
            timeLabel: this.getAttribute('time-label') || 'Time',
            confirmLabel: this.getAttribute('confirm-label') || 'OK',
        };
    }

    render() {
        this.options = { ...this.options, ...this.getOptions() };
        let data = JSON.stringify(this.options);

        this.innerHTML = `
            <div class="relative" data-datepicker-root x-data='datepicker(${data})' @mousedown.window="handlePointerDown($event)" @focusout="handleFocusOut" @resize.window="showDatepicker && positionDatepicker()" @scroll.window="showDatepicker && positionDatepicker()">
                <div class="relative">
                    <input type="text" id="${this.id || ''}" class="pe-11 cursor-pointer input" readonly x-ref="input" :placeholder="options.placeholder" @focus="openDatepicker()" @click="openDatepicker()" x-model="datepickerValue"/>
                    <template x-if="options.value">
                        <button type="button" @click="clearValue()" class="block absolute end-3 top-1/2 text-xl -translate-y-1/2 ti ti-x text-content-dimmed hover:text-content"></button>
                    </template>

                    <template x-if="!options.value">
                        <i class="block absolute end-3 top-1/2 text-2xl -translate-y-1/2 pointer-events-none ti ti-calendar text-content-dimmed"></i>
                    </template>
        
                    <template x-teleport="body">
                        <div class="p-4 w-72 max-w-[calc(100vw-2rem)] text-base menu" :data-open="showDatepicker" tabindex="0" x-ref="menu" @mousedown.stop>
                            <div class="flex flex-col gap-3">
                                <div class="flex justify-between items-center">
                                    <div class="flex gap-1 items-center text-lg">
                                        <span x-text="getMonthName(month)" class="font-bold capitalize"></span>
                                        <span x-text="year" class="font-normal text-content-dimmed"></span>
                                    </div>

                                    <div class="flex items-center">
                                        <button type="button" class="text-2xl transition duration-100 ease-in-out cursor-pointer ti ti-chevron-left text-content-dimmed hover:text-content rtl:rotate-180" :disabled="isFirstMonth()" @click="previousMonth()"></button>
                                        <button type="button" class="text-2xl transition duration-100 ease-in-out cursor-pointer ti ti-chevron-right text-content-dimmed hover:text-content rtl:rotate-180" :disabled="isLastMonth()" @click="nextMonth()"></button>
                                    </div>
                                </div>

                                <div class="grid grid-cols-7 gap-1 text-xs text-center text-content-dimmed">
                                    <template x-for="(day, index) in getWeekDays()" :key="index">
                                        <div x-text="day"></div>
                                    </template>
                                </div>

                                <hr/>

                                <div class="grid grid-cols-7 gap-1 text-sm text-center">
                                    <template x-for="blankday in blankdays">
                                        <div class="pt-[100%]"></div>
                                    </template>

                                    <template x-for="(date, dateIndex) in no_of_days" :key="dateIndex">
                                        <div class="relative pt-[100%]">
                                            <template x-if="isToday(date)">
                                                <div class="absolute bottom-0 left-1/2 z-10 w-1 h-1 rounded-full -translate-x-1/2" :class="isSelected(date) ? 'bg-accent-content' : 'bg-failure'"></div>
                                            </template>

                                            <button type="button" @click="selectDate(date)" x-text="date" class="flex absolute inset-0 justify-center items-center rounded-lg transition" :disabled="isDisabled(date)" :aria-pressed="isSelected(date)" :class="isSelected(date) ? 'bg-accent text-accent-content font-semibold shadow-sm' : 'hover:scale-125 hover:bg-line-dimmed'"></button>
                                        </div>
                                    </template>
                                </div>

                                <template x-if="options.withTime">
                                    <div class="flex gap-2 items-end border-t border-line pt-3">
                                        <label class="grid grow gap-1 text-xs text-content-dimmed">
                                            <span x-text="options.timeLabel"></span>
                                            <span class="relative block">
                                                <i class="ti ti-clock absolute start-3 top-1/2 -translate-y-1/2 text-lg pointer-events-none"></i>
                                                <input type="time" class="input h-10 ps-10" x-model="selectedTime" @input="setTime($event.target.value)" :disabled="!selectedDate" :aria-label="options.timeLabel">
                                            </span>
                                        </label>
                                        <button type="button" class="button button-sm button-accent h-10" @click="closeDatepicker()" :disabled="!selectedDate" x-text="options.confirmLabel"></button>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        `;

    }
}
