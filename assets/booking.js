(function () {
    'use strict';

    document.querySelectorAll('.sbs-calendar').forEach(function (calendar) {
        var months = Array.prototype.slice.call(calendar.querySelectorAll('.sbs-month'));
        if (!months.length) {
            return;
        }

        var index = 0;
        var label = calendar.querySelector('.sbs-month-current');
        var previous = calendar.querySelector('.sbs-month-prev');
        var next = calendar.querySelector('.sbs-month-next');

        function showMonth() {
            months.forEach(function (month, monthIndex) {
                month.hidden = monthIndex !== index;
            });
            label.textContent = months[index].dataset.label;
            previous.disabled = index === 0;
            next.disabled = index === months.length - 1;
        }

        previous.addEventListener('click', function () {
            if (index > 0) {
                index -= 1;
                showMonth();
            }
        });
        next.addEventListener('click', function () {
            if (index < months.length - 1) {
                index += 1;
                showMonth();
            }
        });
        showMonth();
    });

    document.querySelectorAll('.sbs-date-add-toggle').forEach(function (button) {
        var form = document.getElementById(button.getAttribute('aria-controls'));
        if (!form) {
            return;
        }

        button.addEventListener('click', function () {
            var isExpanded = button.getAttribute('aria-expanded') === 'true';
            button.setAttribute('aria-expanded', String(!isExpanded));
            form.hidden = isExpanded;

            if (!isExpanded) {
                form.querySelector('input[name="start_time"]').focus();
            }
        });
    });
})();
