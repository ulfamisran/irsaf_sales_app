<script>
    (function () {
        function submitButtons(form) {
            return form.querySelectorAll('button[type="submit"], input[type="submit"]');
        }

        function rememberLabels(form) {
            submitButtons(form).forEach(function (btn) {
                if (!btn.dataset.originalLabel) {
                    btn.dataset.originalLabel = btn.tagName === 'INPUT' ? btn.value : btn.innerHTML;
                }
            });
        }

        function showSaving(form) {
            const label = form.dataset.submittingLabel || @json(__('Menyimpan...'));
            rememberLabels(form);
            submitButtons(form).forEach(function (btn) {
                btn.setAttribute('aria-disabled', 'true');
                if (btn.tagName === 'INPUT') {
                    btn.value = label;
                } else {
                    btn.textContent = label;
                }
            });
        }

        function disableButtons(form) {
            submitButtons(form).forEach(function (btn) {
                btn.disabled = true;
            });
        }

        function unlockForm(form) {
            form.dataset.submitting = '0';
            submitButtons(form).forEach(function (btn) {
                btn.disabled = false;
                btn.removeAttribute('aria-disabled');
                if (btn.dataset.originalLabel) {
                    if (btn.tagName === 'INPUT') {
                        btn.value = btn.dataset.originalLabel;
                    } else {
                        btn.innerHTML = btn.dataset.originalLabel;
                    }
                }
            });
            form.dispatchEvent(new CustomEvent('once-submit:reset'));
        }

        function bindOnceSubmit(form) {
            if (form.dataset.onceSubmitBound === '1') return;
            form.dataset.onceSubmitBound = '1';
            form.addEventListener('submit', function (event) {
                if (form.dataset.submitting === '1') {
                    event.preventDefault();
                    event.stopPropagation();
                    return;
                }

                form.dataset.submitting = '1';
                showSaving(form);

                window.setTimeout(function () {
                    if (event.defaultPrevented) {
                        unlockForm(form);
                        return;
                    }
                    disableButtons(form);
                }, 0);
            });
        }

        document.querySelectorAll('form[data-once-submit]').forEach(bindOnceSubmit);

        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) return;
            document.querySelectorAll('form[data-once-submit]').forEach(unlockForm);
        });
    })();
</script>
