(function () {
    'use strict';

    if (window.__phrameFormInitialized) {
        return;
    }
    window.__phrameFormInitialized = true;

    function slugify(value) {
        var normalized = String(value || '')
            .replace(/[æÆ]/g, 'ae')
            .replace(/[øØ]/g, 'o')
            .replace(/[åÅ]/g, 'a')
            .replace(/ß/g, 'ss')
            .replace(/[đĐ]/g, 'd')
            .replace(/[łŁ]/g, 'l');

        if (typeof normalized.normalize === 'function') {
            normalized = normalized.normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
        }

        return normalized
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
    }

    function isValidHexColor(value) {
        return /^#[0-9a-fA-F]{6}$/.test(String(value || '').trim());
    }

    function revealColorControls(root) {
        var controls = root.querySelectorAll(
            '[data-color-field] [data-color-hex], [data-color-field] [data-color-clear], [data-color-field="multi"] [data-color-picker]'
        );
        for (var i = 0; i < controls.length; i += 1) {
            controls[i].hidden = false;
            controls[i].disabled = false;
        }
    }

    function handleColorControlChange(event) {
        var target = event.target;
        if (!(target instanceof HTMLInputElement)) {
            return;
        }

        var container = target.closest('[data-color-field]');
        if (!container) {
            return;
        }

        var picker = container.querySelector('[data-color-picker]');
        var hexInput = container.querySelector('[data-color-hex]');
        var enabledCheckbox = container.querySelector('[data-color-enabled]');

        if (target.matches('[data-color-picker]')) {
            var normalizedPicker = String(target.value || '').toLowerCase();
            if (hexInput instanceof HTMLInputElement) {
                hexInput.value = normalizedPicker;
            }
            if (enabledCheckbox instanceof HTMLInputElement) {
                enabledCheckbox.checked = true;
            }
            return;
        }

        if (target.matches('[data-color-hex]')) {
            var trimmed = String(target.value || '').trim();
            if (isValidHexColor(trimmed)) {
                if (picker instanceof HTMLInputElement) {
                    picker.value = trimmed.toLowerCase();
                }
                if (enabledCheckbox instanceof HTMLInputElement) {
                    enabledCheckbox.checked = true;
                }
            } else if (trimmed === '' && enabledCheckbox instanceof HTMLInputElement) {
                enabledCheckbox.checked = false;
            }
            return;
        }

        if (target.matches('[data-color-enabled]')) {
            if (target.checked) {
                if (
                    hexInput instanceof HTMLInputElement &&
                    !isValidHexColor(hexInput.value) &&
                    picker instanceof HTMLInputElement &&
                    isValidHexColor(picker.value)
                ) {
                    hexInput.value = picker.value.toLowerCase();
                }
            } else if (hexInput instanceof HTMLInputElement) {
                hexInput.value = '';
            }
        }
    }

    function initRepeaters() {
        document.addEventListener('click', function (event) {
            var target = event.target;
            if (!(target instanceof Element)) {
                return;
            }

            var addButton = target.closest('[data-repeater-add]');
            if (addButton) {
                var container = addButton.closest('[data-repeater]');
                if (!container) {
                    return;
                }

                var list = container.querySelector('[data-repeater-list]');
                var template = container.querySelector('template[data-repeater-template]');
                if (!list || !template) {
                    return;
                }

                var maxAttr = container.getAttribute('data-repeater-max');
                var maxRows = maxAttr ? parseInt(maxAttr, 10) : 0;
                if (maxRows > 0 && list.querySelectorAll('[data-repeater-row]').length >= maxRows) {
                    return;
                }

                var fragment = template.content.cloneNode(true);
                var addedRow = fragment.querySelector('[data-repeater-row]');
                revealColorControls(fragment);
                list.appendChild(fragment);
                if (addedRow && typeof window.CustomEvent === 'function') {
                    addedRow.dispatchEvent(new window.CustomEvent('phrame:repeater-row-added', {
                        bubbles: true,
                        detail: { container: container, row: addedRow }
                    }));
                }
                return;
            }

            var removeButton = target.closest('[data-repeater-remove]');
            if (removeButton) {
                var row = removeButton.closest('[data-repeater-row]');
                var removeContainer = removeButton.closest('[data-repeater]');
                if (row && row.parentNode) {
                    row.parentNode.removeChild(row);
                    if (removeContainer && typeof window.CustomEvent === 'function') {
                        removeContainer.dispatchEvent(new window.CustomEvent('phrame:repeater-row-removed', {
                            bubbles: true,
                            detail: { container: removeContainer }
                        }));
                    }
                }
            }
        });
    }

    function initAutoSlug() {
        var targets = document.querySelectorAll('input[data-slug-target]');
        for (var i = 0; i < targets.length; i += 1) {
            (function (target) {
                var sourceId = target.getAttribute('data-slug-source');
                if (!sourceId) {
                    return;
                }

                var source = document.getElementById(sourceId);
                if (!source || !('value' in source)) {
                    return;
                }

                var manualOverride = String(target.value || '').trim() !== '';

                target.addEventListener('input', function () {
                    manualOverride = String(target.value || '').trim() !== '';
                });

                source.addEventListener('input', function () {
                    if (manualOverride) {
                        return;
                    }

                    target.value = slugify(source.value);
                });
            })(targets[i]);
        }
    }

    function initColorFields() {
        revealColorControls(document);

        document.addEventListener('input', handleColorControlChange);
        document.addEventListener('change', handleColorControlChange);

        document.addEventListener('click', function (event) {
            var target = event.target;
            if (!(target instanceof Element)) {
                return;
            }

            var clearButton = target.closest('[data-color-clear]');
            if (!clearButton) {
                return;
            }

            var container = clearButton.closest('[data-color-field]');
            if (!container) {
                return;
            }

            var enabledCheckbox = container.querySelector('[data-color-enabled]');
            var hexInput = container.querySelector('[data-color-hex]');

            if (enabledCheckbox instanceof HTMLInputElement) {
                enabledCheckbox.checked = false;
            }
            if (hexInput instanceof HTMLInputElement) {
                hexInput.value = '';
            }
        });
    }

    function boot() {
        initRepeaters();
        initAutoSlug();
        initColorFields();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
