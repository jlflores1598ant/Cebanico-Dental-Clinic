document.addEventListener("DOMContentLoaded", () => {
    const form = document.querySelector('.appointment-form');
    const serviceCheckboxes = Array.from(document.querySelectorAll('input[name="service[]"]'));
    const servicesGrid = document.getElementById('servicesGrid');
    const selectedServiceCount = document.getElementById('selectedServiceCount');
    const timeSelect = document.getElementById('appointmentTime');
    const consentCheckbox = document.getElementById('consent');

    // Fixed clinic schedule + slots already held by active (non-cancelled) bookings
    const clinicTimeSlots = Array.isArray(window.CLINIC_TIME_SLOTS) ? window.CLINIC_TIME_SLOTS : [];
    const bookedSlots = window.BOOKED_SLOTS || {};

    // Custom Calendar Elements
    const customDatePicker = document.getElementById('customDatePicker');
    const hiddenDateInput = document.getElementById('appointmentDate');
    const dateDisplayBtn = document.getElementById('appointmentDateDisplay');
    const dateDisplayText = document.getElementById('appointmentDateText');
    const calendarPopover = document.getElementById('calendarPopover');
    const calPrevMonthBtn = document.getElementById('calPrevMonth');
    const calNextMonthBtn = document.getElementById('calNextMonth');
    const calMonthSelect = document.getElementById('calMonthSelect');
    const calYearSelect = document.getElementById('calYearSelect');
    const calDaysGrid = document.getElementById('calDaysGrid');

    // Pop-up Elements
    const popup = document.getElementById('restrictionPopup');
    const popupTitle = document.getElementById('restrictionPopupTitle');
    const popupMsg = document.getElementById('restrictionPopupMsg');
    const closePopupBtn = document.getElementById('closeRestrictionPopup');
    let popupTimeout;

    function showRestrictionPopup(message, targetEl = null, title = "Input Restriction") {
        if (!popup) return;
        if (!popupMsg) return;
        if (!popupTitle) return;

        popupTitle.textContent = title;
        popupMsg.textContent = message;
        popup.classList.add('show');

        if (targetEl) {
            targetEl.classList.remove('input-error');
            void targetEl.offsetWidth;
            targetEl.classList.add('input-error');
            setTimeout(() => targetEl.classList.remove('input-error'), 1500);
        }

        clearTimeout(popupTimeout);
        popupTimeout = setTimeout(() => {
            popup.classList.remove('show');
        }, 3800);
    }

    if (closePopupBtn && popup) {
        closePopupBtn.addEventListener('click', () => {
            popup.classList.remove('show');
            clearTimeout(popupTimeout);
        });
    }

    // ========================================================
    // Custom Calendar: Shows ONLY Current Year and Next Year
    // ========================================================
    const now = new Date();
    const currentYear = now.getFullYear();
    const maxAllowedYear = currentYear + 1;
    const currentMonth = now.getMonth();
    const currentDay = now.getDate();

    const monthNames = [
        "January", "February", "March", "April", "May", "June",
        "July", "August", "September", "October", "November", "December"
    ];
    const shortMonthNames = [
        "Jan", "Feb", "Mar", "Apr", "May", "Jun",
        "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"
    ];

    let viewYear = currentYear;
    let viewMonth = currentMonth;

    function formatIsoDate(year, monthIndex, day) {
        const m = String(monthIndex + 1).padStart(2, '0');
        const d = String(day).padStart(2, '0');
        return `${year}-${m}-${d}`;
    }

    function formatDisplayDate(year, monthIndex, day) {
        return `${shortMonthNames[monthIndex]} ${day}, ${year}`;
    }

    function populateYearAndMonthControls() {
        if (!calYearSelect) return;
        if (!calMonthSelect) return;

        // Only add current year and next year so past/far-future years are never visible
        calYearSelect.innerHTML = '';
        const allowedYears = [currentYear, maxAllowedYear];
        allowedYears.forEach((yr) => {
            const opt = document.createElement('option');
            opt.value = String(yr);
            opt.textContent = String(yr);
            calYearSelect.appendChild(opt);
        });

        calMonthSelect.innerHTML = '';
        monthNames.forEach((name, idx) => {
            const opt = document.createElement('option');
            opt.value = String(idx);
            opt.textContent = name;
            calMonthSelect.appendChild(opt);
        });
    }

    function renderCalendar() {
        if (!calDaysGrid) return;
        if (!calMonthSelect) return;
        if (!calYearSelect) return;

        calYearSelect.value = String(viewYear);

        // Hide past months in the current year so users cannot see or pick them
        Array.from(calMonthSelect.options).forEach((opt) => {
            const mIdx = Number(opt.value);
            const isPastMonth = (viewYear === currentYear && mIdx < currentMonth);
            opt.hidden = isPastMonth;
            opt.disabled = isPastMonth;
        });
        calMonthSelect.value = String(viewMonth);

        if (calPrevMonthBtn) {
            calPrevMonthBtn.disabled = (viewYear === currentYear && viewMonth === currentMonth);
        }
        if (calNextMonthBtn) {
            calNextMonthBtn.disabled = (viewYear === maxAllowedYear && viewMonth === 11);
        }

        calDaysGrid.innerHTML = '';

        const firstDayOfWeek = new Date(viewYear, viewMonth, 1).getDay();
        const daysInMonth = new Date(viewYear, viewMonth + 1, 0).getDate();
        const selectedIso = hiddenDateInput ? hiddenDateInput.value : '';
        const todayIso = formatIsoDate(currentYear, currentMonth, currentDay);

        for (let i = 0; i < firstDayOfWeek; i++) {
            const emptyCell = document.createElement('span');
            emptyCell.className = 'cal-empty';
            calDaysGrid.appendChild(emptyCell);
        }

        for (let day = 1; day <= daysInMonth; day++) {
            const dayBtn = document.createElement('button');
            dayBtn.type = 'button';
            dayBtn.className = 'cal-day';
            dayBtn.textContent = String(day);

            const cellDate = new Date(viewYear, viewMonth, day);
            const cellIso = formatIsoDate(viewYear, viewMonth, day);
            const isPastDay = (viewYear === currentYear && viewMonth === currentMonth && day < currentDay);
            const isThursday = (cellDate.getDay() === 4);

            if (cellIso === todayIso) {
                dayBtn.classList.add('is-today');
            }
            if (cellIso === selectedIso) {
                dayBtn.classList.add('is-selected');
            }

            if (isPastDay) {
                dayBtn.classList.add('is-disabled');
                dayBtn.addEventListener('click', () => {
                    showRestrictionPopup(
                        "You cannot select a past date. Please choose today or an upcoming date.",
                        dateDisplayBtn,
                        "Invalid Date"
                    );
                });
            } else if (isThursday) {
                dayBtn.classList.add('is-closed');
                dayBtn.title = "Clinic closed on Thursdays";
                dayBtn.addEventListener('click', () => {
                    showRestrictionPopup(
                        "Cebanico Dental Clinic is closed on Thursdays. Please choose another day.",
                        dateDisplayBtn,
                        "Clinic Closed on Thursdays"
                    );
                });
            } else {
                dayBtn.addEventListener('click', () => {
                    if (hiddenDateInput) {
                        hiddenDateInput.value = cellIso;
                    }
                    if (dateDisplayText) {
                        dateDisplayText.textContent = formatDisplayDate(viewYear, viewMonth, day);
                        dateDisplayText.classList.remove('date-placeholder');
                    }
                    renderTimeSlots(cellIso);
                    closeCalendar();
                });
            }

            calDaysGrid.appendChild(dayBtn);
        }
    }

    function openCalendar() {
        if (!calendarPopover) return;
        if (!dateDisplayBtn) return;

        renderCalendar();

        // Check viewport space so the calendar always fits on screen without scrolling
        const btnRect = dateDisplayBtn.getBoundingClientRect();
        const spaceAbove = btnRect.top;
        const spaceBelow = window.innerHeight - btnRect.bottom;

        if (spaceAbove < 290 && spaceBelow > spaceAbove) {
            calendarPopover.classList.add('open-down');
        } else {
            calendarPopover.classList.remove('open-down');
        }

        calendarPopover.classList.add('open');
        dateDisplayBtn.setAttribute('aria-expanded', 'true');
    }

    function closeCalendar() {
        if (!calendarPopover) return;
        if (!dateDisplayBtn) return;
        calendarPopover.classList.remove('open');
        dateDisplayBtn.setAttribute('aria-expanded', 'false');
    }

    if (customDatePicker && dateDisplayBtn && calendarPopover) {
        populateYearAndMonthControls();
        renderCalendar();

        dateDisplayBtn.addEventListener('click', () => {
            if (calendarPopover.classList.contains('open')) {
                closeCalendar();
            } else {
                openCalendar();
            }
        });

        if (calYearSelect) {
            calYearSelect.addEventListener('change', () => {
                viewYear = Number(calYearSelect.value);
                if (viewYear === currentYear && viewMonth < currentMonth) {
                    viewMonth = currentMonth;
                }
                renderCalendar();
            });
        }

        if (calMonthSelect) {
            calMonthSelect.addEventListener('change', () => {
                viewMonth = Number(calMonthSelect.value);
                renderCalendar();
            });
        }

        if (calPrevMonthBtn) {
            calPrevMonthBtn.addEventListener('click', () => {
                if (viewYear === currentYear && viewMonth === currentMonth) return;
                viewMonth -= 1;
                if (viewMonth < 0) {
                    viewMonth = 11;
                    viewYear -= 1;
                }
                renderCalendar();
            });
        }

        if (calNextMonthBtn) {
            calNextMonthBtn.addEventListener('click', () => {
                if (viewYear === maxAllowedYear && viewMonth === 11) return;
                viewMonth += 1;
                if (viewMonth > 11) {
                    viewMonth = 0;
                    viewYear += 1;
                }
                renderCalendar();
            });
        }

        document.addEventListener('click', (e) => {
            if (!customDatePicker.contains(e.target)) {
                closeCalendar();
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                closeCalendar();
            }
        });
    }

    // ========================================================
    // Preferred Time: fixed slots per day. A cancelled booking's slot shows
    // as Open again; other patients keep their own times (nothing moves up).
    // ========================================================
    function renderTimeSlots(dateIso) {
        if (!timeSelect) return;

        const previous = timeSelect.value;
        const taken = new Set(bookedSlots[dateIso] || []);
        timeSelect.innerHTML = '';

        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = dateIso ? 'Select open time slot' : 'Select a date first';
        timeSelect.appendChild(placeholder);

        if (!dateIso) {
            timeSelect.disabled = true;
            return;
        }

        // Hide slots that already passed when booking for today
        const nowTime = new Date();
        const isToday = dateIso === formatIsoDate(nowTime.getFullYear(), nowTime.getMonth(), nowTime.getDate());

        clinicTimeSlots.forEach((slot) => {
            const opt = document.createElement('option');
            opt.value = slot;

            const match = /^(\d{1,2}):(\d{2})\s*(AM|PM)$/i.exec(slot);
            let hasPassed = false;
            if (isToday && match) {
                let hour = Number(match[1]) % 12;
                if (match[3].toUpperCase() === 'PM') hour += 12;
                hasPassed = (hour * 60 + Number(match[2])) <= (nowTime.getHours() * 60 + nowTime.getMinutes());
            }

            if (taken.has(slot)) {
                opt.disabled = true;
                opt.textContent = `${slot} — Booked`;
            } else if (hasPassed) {
                opt.disabled = true;
                opt.textContent = `${slot} — Unavailable`;
            } else {
                opt.textContent = `${slot} — Open`;
                if (slot === previous) opt.selected = true;
            }
            timeSelect.appendChild(opt);
        });

        timeSelect.disabled = false;
    }

    // ========================================================
    // Services: one or more, with a live "selected" counter
    // ========================================================
    function updateSelectedServiceCount() {
        if (!selectedServiceCount) return;
        const count = serviceCheckboxes.filter((cb) => cb.checked).length;
        selectedServiceCount.textContent = `${count} selected`;
        serviceCheckboxes.forEach((cb) => {
            const tile = cb.closest('.service-tile');
            if (tile) tile.classList.toggle('is-checked', cb.checked);
        });
    }

    if (servicesGrid) {
        servicesGrid.addEventListener('change', updateSelectedServiceCount);
    }

    // Start from a clean form every time the page is shown (including Back/Forward)
    window.addEventListener('pageshow', () => {
        if (form) form.reset();
        if (hiddenDateInput) hiddenDateInput.value = '';
        if (dateDisplayText) {
            dateDisplayText.textContent = 'Select date';
            dateDisplayText.classList.add('date-placeholder');
        }
        renderTimeSlots('');
        updateSelectedServiceCount();
    });

    // ========================================================
    // Form Submission Validation
    // ========================================================
    if (form) {
        form.addEventListener('submit', function (e) {
            if (!serviceCheckboxes.some((cb) => cb.checked)) {
                e.preventDefault();
                showRestrictionPopup(
                    "Please select at least one dental service you want to book.",
                    servicesGrid,
                    "Service Required"
                );
                return;
            }

            if (!hiddenDateInput) {
                e.preventDefault();
                return;
            }
            if (hiddenDateInput.value === "") {
                e.preventDefault();
                if (dateDisplayBtn) dateDisplayBtn.focus();
                openCalendar();
                showRestrictionPopup(
                    "Please select your preferred day of appointment.",
                    dateDisplayBtn,
                    "Appointment Date Required"
                );
                return;
            }

            if (timeSelect && timeSelect.value === "") {
                e.preventDefault();
                timeSelect.focus();
                showRestrictionPopup(
                    "Please select an open time slot for your appointment.",
                    timeSelect,
                    "Preferred Time Required"
                );
                return;
            }

            if (!consentCheckbox) {
                e.preventDefault();
                return;
            }
            if (!consentCheckbox.checked) {
                e.preventDefault();
                consentCheckbox.focus();
                showRestrictionPopup(
                    "Please check the consent box so we can contact you about this appointment.",
                    consentCheckbox,
                    "Consent Required"
                );
                return;
            }
        });
    }
});
