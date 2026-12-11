document.addEventListener("DOMContentLoaded", function() {
    let h;
    const settingsGroupSlugs = ['pages', 'object-cache', 'css', 'javascript', 'images', 'fonts', 'compatibility', 'integrations'];
    const $fastpixelTabs = jQuery("#fastpixel-tabs");
    const $settingsParent = jQuery('.fastpixel-settings-parent');
    const $settingsToggle = jQuery('.fastpixel-settings-toggle');
    const $settingsChildren = jQuery('.fastpixel-settings-child');

    function fastpixelSetSettingsGroupState(open) {
        if (!$settingsParent.length) {
            return;
        }
        const collapsed = !open;
        $settingsParent.toggleClass('collapsed', collapsed);
        $settingsToggle.attr('aria-expanded', open ? 'true' : 'false');
        $settingsChildren.toggleClass('collapsed', collapsed);
    }

    function fastpixelEnsureSettingsGroupOpenFor(slug) {
        if (!$settingsParent.length || !slug) {
            return;
        }
        if (settingsGroupSlugs.indexOf(slug) !== -1) {
            fastpixelSetSettingsGroupState(true);
        }
    }

    function fastpixelGetTabIndexBySlug(slug) {
        let index = -1;
        if (!slug) {
            return index;
        }
        $fastpixelTabs.find('menu a.fastpixel-tab').each(function(tabIndex) {
            if (jQuery(this).attr('href') === '#' + slug) {
                index = tabIndex;
                return false;
            }
        });
        return index;
    }

    if ($settingsToggle.length) {
        $settingsToggle.on('click', function(e) {
            e.preventDefault();
            const collapsed = $settingsParent.hasClass('collapsed');
            fastpixelSetSettingsGroupState(collapsed);
        });
    }

    $fastpixelTabs.tabs({
        create: function (e, ui) {
            h = "#" + ui.panel.attr("id"); 
            fastpixelEnsureSettingsGroupOpenFor(ui.panel.attr("id"));
        },
        activate: function (e, ui) {
            h = "#" + ui.newPanel.attr("id");
            fastpixelEnsureSettingsGroupOpenFor(ui.newPanel.attr("id"));
            if (window.location.hash !== h) {
                window.history.pushState(null, null, h);
            }
            const mobile_menu = jQuery('.fastpixel-mobile-header-menu');
            if (mobile_menu.hasClass('opened')) {
                mobile_menu.removeClass('opened').addClass('closed');
                jQuery('article.fastpixel-settings menu').removeClass('opened').addClass('closed');
            }
        }
    });
    fastpixelSetSettingsGroupState(true);
    function fastpixelOnHashChange() {
        let hash = window.location.hash.replace('#', '');
        let index = fastpixelGetTabIndexBySlug(hash);
        if (index > -1) {
            $fastpixelTabs.tabs("option", "active", index);
        }
    }
    window.addEventListener("hashchange", fastpixelOnHashChange, false);
    fastpixelOnHashChange();

    jQuery('.fastpixel-website-accelerator-wrap').on('click', '.help-center [data-fastpixel-chat-trigger="1"], .help-center a.button-setting[href="#"]', function (e) {
        e.preventDefault();
        e.stopPropagation();
        if (typeof e.stopImmediatePropagation === 'function') {
            e.stopImmediatePropagation();
        }

        // The ShortPixel chat widget has no JS API: open it by clicking its bubble (only when closed).
        var bubble = document.getElementById('kbcb-btn');
        var chatFrame = document.getElementById('kbcb-frame');
        if (bubble && !(chatFrame && chatFrame.classList.contains('kbcb-open'))) {
            bubble.click();
        }
    });

    function fastpixelToggleUpgradeBanner() {
        const $upgradeBanner = jQuery('.fastpixel-website-accelerator-wrap .upgrade-banner');
        if (!$upgradeBanner.length || typeof fastpixel_backend === 'undefined' || !fastpixel_backend.ajax_url || !fastpixel_backend.domain_check_nonce) {
            return;
        }

        jQuery.ajax({
            url: fastpixel_backend.ajax_url,
            type: 'POST',
            data: {
                action: 'fastpixel_check_domain',
                nonce: fastpixel_backend.domain_check_nonce
            },
            success: function(response) {
                if (response && response.success && response.data && response.data.unlimited === false) {
                    $upgradeBanner.removeAttr('hidden');
                }
            }
        });
    }
    fastpixelToggleUpgradeBanner();

    // Global Cache card (Pages tab): "Check status" re-syncs the state from the dashboard and
    // swaps in the re-rendered card; "Deactivate…" opens a confirmation leading to the dashboard.
    jQuery(document).on('click', '[data-fastpixel-gc-check]', function() {
        const $button = jQuery(this);
        const $card = $button.closest('#fastpixel-global-cache');
        const $message = $card.find('.fastpixel-gc-message');
        if ($button.prop('disabled') || typeof fastpixel_backend === 'undefined') {
            return;
        }
        const label = $button.text();
        $message.text('').removeClass('is-success is-error').attr('hidden', true);
        $button.prop('disabled', true).addClass('is-loading').text(fastpixel_backend.global_cache_checking_text);
        jQuery.ajax({
            url: fastpixel_backend.ajax_url,
            type: 'POST',
            data: {
                action: 'fastpixel_global_cache_check_status',
                nonce: fastpixel_backend.global_cache_nonce
            },
            success: function(response) {
                if (response && response.success && response.data && response.data.html) {
                    $card.replaceWith(response.data.html);
                    return;
                }
                fastpixelShowGlobalCacheError($card, $message, response);
            },
            error: function(xhr) {
                fastpixelShowGlobalCacheError($card, $message, xhr.responseJSON);
            },
            complete: function() {
                // only reached on the old card when it was not replaced
                $button.prop('disabled', false).removeClass('is-loading').text(label);
            }
        });
    });

    function fastpixelShowGlobalCacheError($card, $message, response) {
        const text = response && response.data && response.data.message ? response.data.message : fastpixel_backend.global_cache_error_text;
        $message.text(text).removeClass('is-success').addClass('is-error').removeAttr('hidden');
        // a failed check of a site that isn't set up shows "Not set up" in red, same as a check that says so
        $card.find('.fastpixel-gc-badge:not(.is-active)').addClass('is-missing');
    }

    jQuery(document).on('click', '[data-fastpixel-gc-deactivate]', function() {
        const dialog = jQuery(this).closest('#fastpixel-global-cache').find('.fastpixel-gc-dialog').get(0);
        if (dialog && typeof dialog.showModal === 'function') {
            dialog.showModal();
        }
    });

    jQuery(document).on('click', '[data-fastpixel-gc-close]', function() {
        const dialog = jQuery(this).closest('.fastpixel-gc-dialog').get(0);
        if (dialog) {
            dialog.close();
        }
    });

    // a click on the backdrop lands on the dialog element itself
    jQuery(document).on('click', '.fastpixel-gc-dialog', function(event) {
        if (event.target === this) {
            this.close();
        }
    });

    function fastpixelSetAssetExclusionsDisabled(container, disabled) {
        const hidden = container.querySelector('[data-fastpixel-exclusion-rules]');
        const typeInput = container.querySelector('[data-fastpixel-exclusion-type]');
        const patternInput = container.querySelector('[data-fastpixel-exclusion-pattern]');
        const behaviorInput = container.querySelector('[data-fastpixel-exclusion-behavior]');
        const addButton = container.querySelector('[data-fastpixel-exclusion-add]');

        container.classList.toggle('fastpixel-asset-exclusions-disabled', disabled);
        container.setAttribute('aria-disabled', disabled ? 'true' : 'false');

        if (hidden) {
            hidden.disabled = disabled;
        }
        if (typeInput) {
            typeInput.disabled = disabled;
        }
        if (patternInput) {
            patternInput.disabled = disabled;
            patternInput.readOnly = disabled;
        }
        if (behaviorInput && behaviorInput.tagName === 'SELECT') {
            behaviorInput.disabled = disabled;
        }
        if (addButton) {
            addButton.disabled = disabled;
        }
    }

    function fastpixelOnOptimizationChange(disable = true) {
        document.querySelectorAll('[data-depends-on="fastpixel-javascript-optimization"]').forEach(function(element) {
            if (element.hasAttribute('data-fastpixel-asset-exclusions')) {
                fastpixelSetAssetExclusionsDisabled(element, disable);
                return;
            }

            if ('readOnly' in element) {
                element.readOnly = disable;
            } else if ('disabled' in element) {
                element.disabled = disable;
            }
        });
    }

    //adding custom event to have ability to trigger it programmatically and avoid loop triggering
    jQuery('input[name="fastpixel_javascript_optimization"]').on('fastpixelChange', function () {
        const checked = jQuery(this).prop('checked');
        if (checked) {
            const value = jQuery(this).val();
            const disable = (parseInt(value, 10) === 3);
            fastpixelOnOptimizationChange(disable);
        }
    });
    jQuery('input[name="fastpixel_javascript_optimization"]').on('change', function () {
        jQuery(this).trigger('fastpixelChange');
    });
    jQuery('.fastpixel-horizontal-selector input').on('change', function($) {
        const value = jQuery(this).val();
        jQuery(this).parents('.fastpixel-horizontal-selector').find('.fastpixel-horizontal-selector-settings-description').addClass('fastpixel-desc-hidden'); 
        jQuery(this).parents('.fastpixel-horizontal-selector').find('.fastpixel-horizontal-selector-settings-description[data-value="'+value+'"]').removeClass('fastpixel-desc-hidden'); 
    });
    if (jQuery('.fastpixel-horizontal-selector input').length > 0) {
        jQuery('.fastpixel-horizontal-selector input:checked').trigger('change');
    }

    function fastpixelInitAssetExclusions(container) {
        const hidden = container.querySelector('[data-fastpixel-exclusion-rules]');
        const list = container.querySelector('[data-fastpixel-exclusion-list]');
        const count = container.querySelector('[data-fastpixel-exclusion-count]');
        const typeInput = container.querySelector('[data-fastpixel-exclusion-type]');
        const patternInput = container.querySelector('[data-fastpixel-exclusion-pattern]');
        const behaviorInput = container.querySelector('[data-fastpixel-exclusion-behavior]');
        const addButton = container.querySelector('[data-fastpixel-exclusion-add]');
        const allowRegex = container.getAttribute('data-allow-regex') === '1';
        const allowNodelay = container.getAttribute('data-allow-nodelay') === '1';
        const rulesLabel = container.getAttribute('data-rules-label') || 'rules';
        let rules = [];
        let editingIndex = null;

        try {
            const parsed = JSON.parse(hidden.value || '[]');
            if (Array.isArray(parsed)) {
                rules = parsed;
            }
        } catch (e) {
            rules = [];
        }

        function normalizeRule(rule) {
            const type = allowRegex && rule.type === 'regex' ? 'regex' : 'url';
            const behavior = allowNodelay && rule.behavior === 'nodelay' ? 'nodelay' : 'exclude';
            const value = (rule.value || '').trim();
            if (!value) {
                return null;
            }
            return { type: type, value: value, behavior: behavior };
        }

        function setHiddenValue() {
            hidden.value = JSON.stringify(rules);
        }

        function renderRules() {
            list.innerHTML = '';
            rules = rules.map(normalizeRule).filter(Boolean);
            if (editingIndex !== null && !rules[editingIndex]) {
                editingIndex = null;
            }
            rules.forEach(function(rule, index) {
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = 'fastpixel-exclusion-chip fastpixel-exclusion-chip-' + rule.behavior;
                if (index === editingIndex) {
                    chip.className += ' fastpixel-exclusion-chip-editing';
                }
                chip.setAttribute('data-index', index);

                const type = document.createElement('span');
                type.className = 'fastpixel-exclusion-chip-type fastpixel-exclusion-chip-type-' + rule.type;
                type.title = rule.type === 'regex' ? 'RegExp' : 'URL';
                type.textContent = rule.type === 'regex' ? '.*' : '';

                const value = document.createElement('span');
                value.className = 'fastpixel-exclusion-chip-value';
                value.textContent = rule.value;

                const remove = document.createElement('span');
                remove.className = 'fastpixel-exclusion-chip-remove';
                remove.textContent = 'x';
                remove.title = 'Remove';

                chip.appendChild(type);
                chip.appendChild(value);
                chip.appendChild(remove);
                list.appendChild(chip);
            });
            count.textContent = rules.length + ' ' + rulesLabel;
            setHiddenValue();
        }

        function addRule() {
            if (container.classList.contains('fastpixel-asset-exclusions-disabled')) {
                return;
            }
            const nextRule = normalizeRule({
                type: typeInput ? typeInput.value : 'url',
                value: patternInput ? patternInput.value : '',
                behavior: behaviorInput ? behaviorInput.value : 'exclude'
            });
            if (!nextRule) {
                return;
            }
            if (editingIndex !== null && rules[editingIndex]) {
                const duplicate = rules.some(function(rule, idx) {
                    return idx !== editingIndex && rule.type === nextRule.type && rule.value === nextRule.value && rule.behavior === nextRule.behavior;
                });
                if (duplicate) {
                    rules.splice(editingIndex, 1);
                } else {
                    rules[editingIndex] = nextRule;
                }
                editingIndex = null;
            } else {
                const exists = rules.some(function(rule) {
                    return rule.type === nextRule.type && rule.value === nextRule.value && rule.behavior === nextRule.behavior;
                });
                if (!exists) {
                    rules.push(nextRule);
                }
            }
            patternInput.value = '';
            patternInput.focus();
            renderRules();
        }

        addButton.addEventListener('click', addRule);
        patternInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                addRule();
            }
        });
        list.addEventListener('click', function(e) {
            if (container.classList.contains('fastpixel-asset-exclusions-disabled')) {
                return;
            }
            const chip = e.target.closest('[data-index]');
            if (!chip) {
                return;
            }
            const index = parseInt(chip.getAttribute('data-index'), 10);

            // Clicking the "x" removes the rule; clicking anywhere else loads it for editing.
            if (e.target.closest('.fastpixel-exclusion-chip-remove')) {
                rules.splice(index, 1);
                if (editingIndex === index) {
                    editingIndex = null;
                } else if (editingIndex !== null && index < editingIndex) {
                    editingIndex -= 1;
                }
                renderRules();
                return;
            }

            const rule = rules[index];
            if (!rule) {
                return;
            }
            if (typeInput) {
                typeInput.value = rule.type;
            }
            if (patternInput) {
                patternInput.value = rule.value;
            }
            if (behaviorInput) {
                behaviorInput.value = rule.behavior;
            }
            editingIndex = index;
            renderRules();
            if (patternInput) {
                patternInput.focus();
            }
        });

        renderRules();
    }

    document.querySelectorAll('[data-fastpixel-asset-exclusions]').forEach(fastpixelInitAssetExclusions);
    
    //status page
    jQuery(function($) {
        const popupViewportPadding = 12;
        const popupSpacing = 10;
        const popupTriggerSelector = 'span.have-popup, .queued-container, .stale-container';
        function getPopup(el) {
            if (jQuery(el).hasClass('queued-container') || jQuery(el).hasClass('stale-container')) {
                return jQuery(el).next('.pop-up');
            }
            if (jQuery(el).hasClass('queued') || jQuery(el).hasClass('invalidated')) {
                return jQuery(el).parent().next('.pop-up');
            }
            return jQuery(el).next('.pop-up');
        }
        function positionPopup(popup, trigger) {
            popup.removeClass('fastpixel-popup-above');
            popup.css({
                display: 'block',
                visibility: 'hidden'
            });

            const triggerRect = trigger.get(0).getBoundingClientRect();
            const popupWidth = popup.outerWidth();
            const popupHeight = popup.outerHeight();
            const viewportWidth = jQuery(window).width();
            const viewportHeight = jQuery(window).height();

            let left = triggerRect.left + (triggerRect.width / 2) - (popupWidth / 2);
            left = Math.max(
                popupViewportPadding,
                Math.min(left, viewportWidth - popupWidth - popupViewportPadding)
            );

            let top = triggerRect.bottom + popupSpacing;
            const hasRoomBelow = top + popupHeight <= viewportHeight - popupViewportPadding;
            const topPosition = triggerRect.top - popupHeight - popupSpacing;
            if (!hasRoomBelow && topPosition >= popupViewportPadding) {
                top = topPosition;
                popup.addClass('fastpixel-popup-above');
            }

            const arrowLeft = Math.max(
                18,
                Math.min(triggerRect.left + (triggerRect.width / 2) - left, popupWidth - 18)
            );

            popup.css({
                '--fastpixel-popup-arrow-left': `${arrowLeft}px`,
                top: Math.max(popupViewportPadding, top),
                left: left,
                visibility: 'visible'
            });
        }
        function hidePopup(popup) {
            if (!popup || popup.length < 1) {
                return;
            }
            popup.hide().removeClass('fastpixel-popup-above');
        }
        function hideAllPopups() {
            jQuery('.fastpixel-website-accelerator-wrap .pop-up').each(function () {
                hidePopup(jQuery(this));
            });
        }
        function showPopupForTrigger(trigger) {
            const popup = getPopup(trigger);
            if (!popup || popup.length < 1) {
                return;
            }
            const isVisible = popup.is(':visible');
            hideAllPopups();
            if (!isVisible) {
                positionPopup(popup, jQuery(trigger));
            }
        }
        $('.fastpixel-website-accelerator-wrap').on('click', popupTriggerSelector, function (e) {
            e.preventDefault();
            e.stopPropagation();
            showPopupForTrigger(this);
        });
        $(document).on('click', function (e) {
            const target = jQuery(e.target);
            if (!target.closest('.pop-up').length && !target.closest(popupTriggerSelector).length) {
                hideAllPopups();
            }
        });
        $('.fastpixel-website-accelerator-wrap').on('keydown', popupTriggerSelector, function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                showPopupForTrigger(this);
            } else if (e.key === 'Escape') {
                hideAllPopups();
            }
        });
        $(window).on('scroll resize', function () {
            hideAllPopups();
        });
    });

    //global variables
    let fastpixel_cache_request_in_progress = false;
    let fastpixel_delete_cached_request_in_progress = false;
    let fastpixel_performance_request_in_progress = false;
    let fastpixel_performance_refresh_in_progress = false;

    function fastpixelClampPerformanceScore(score) {
        const numericScore = parseFloat(score);
        if (isNaN(numericScore)) {
            return 0;
        }

        return Math.max(0, Math.min(100, numericScore));
    }

    function fastpixelSetPerformanceCircleState(circle, score) {
        const currentScore = fastpixelClampPerformanceScore(score);
        const activeColor = circle.attr('data-active-color') || 'rgb(0, 204, 102)';
        const trackColor = circle.attr('data-track-color') || '#e3f8ed';
        const scoreText = circle.find('.score-text').first();

        circle.css('background', 'conic-gradient(' + activeColor + ' 0% ' + currentScore + '%, ' + trackColor + ' ' + currentScore + '% 100%)');

        if (scoreText.length > 0) {
            scoreText.text(Math.round(currentScore));
        }
    }

    function fastpixelGetPerformanceEase(progress) {
        return 1 - Math.pow(1 - progress, 4);
    }

    function fastpixelAnimatePerformanceCircle(circle) {
        const startScore = fastpixelClampPerformanceScore(circle.attr('data-start-score') || 20);
        const targetScore = fastpixelClampPerformanceScore(circle.attr('data-target-score'));
        const requestFrame = window.requestAnimationFrame || function (callback) {
            return window.setTimeout(function () {
                callback(Date.now());
            }, 16);
        };
        const duration = 950;
        const animationDelay = 90;

        if (circle.attr('data-animated') === '1') {
            return;
        }

        circle.attr('data-animated', '1');
        fastpixelSetPerformanceCircleState(circle, startScore);

        if (startScore === targetScore) {
            return;
        }

        window.setTimeout(function () {
            requestFrame(function (startTime) {
                function step(currentTime) {
                    const progress = Math.min((currentTime - startTime) / duration, 1);
                    const easedProgress = fastpixelGetPerformanceEase(progress);
                    const nextScore = startScore + ((targetScore - startScore) * easedProgress);

                    fastpixelSetPerformanceCircleState(circle, nextScore);

                    if (progress < 1) {
                        requestFrame(step);
                        return;
                    }

                    fastpixelSetPerformanceCircleState(circle, targetScore);
                }

                step(startTime);
            });
        }, animationDelay);
    }

    function fastpixelAnimateHomepagePerformance(container) {
        if (!container || container.length < 1) {
            return;
        }

        container.find('.circle[data-target-score]').each(function () {
            fastpixelAnimatePerformanceCircle(jQuery(this));
        });
    }

    function fastpixelGetHomepagePerformanceSignature(container) {
        if (!container || container.length < 1) {
            return '';
        }

        const circles = container.find('.circle[data-target-score]');
        if (circles.length < 1) {
            return '';
        }

        return circles.map(function () {
            const circle = jQuery(this);
            return [
                circle.attr('data-start-score') || '',
                circle.attr('data-target-score') || '',
                circle.attr('data-active-color') || '',
                circle.attr('data-track-color') || ''
            ].join(':');
        }).get().join('|');
    }

    function fastpixelGetHomepagePerformanceSignatureFromHtml(performanceDisplay) {
        if (typeof performanceDisplay !== 'string' || performanceDisplay.trim() === '') {
            return '';
        }

        return fastpixelGetHomepagePerformanceSignature(jQuery('<div>').html(performanceDisplay));
    }

    function fastpixelSyncHomepagePerformanceState(container, performanceDisplay) {
        const currentCell = container.find('.fastpixel-performance-cell').first();
        const nextCell = jQuery('<div>').html(performanceDisplay).find('.fastpixel-performance-cell').first();

        if (currentCell.length < 1 || nextCell.length < 1) {
            return;
        }

        ['data-state', 'data-url', 'data-html-created-time'].forEach(function (attributeName) {
            const nextValue = nextCell.attr(attributeName);

            if (typeof nextValue === 'undefined') {
                currentCell.removeAttr(attributeName);
                return;
            }

            currentCell.attr(attributeName, nextValue);
        });
    }

    document.addEventListener('submit', function(e) {
        const form = e.target;
        if (!form || !form.closest('.fastpixel-website-accelerator-wrap')) {
            return;
        }

        const submitter = e.submitter || document.activeElement;
        if (!submitter || ['doaction', 'doaction2'].indexOf(submitter.id) === -1) {
            return;
        }

        const action = form.querySelector('select[name="action"]');
        const action2 = form.querySelector('select[name="action2"]');
        const actionValue = action ? action.value : '';
        const action2Value = action2 ? action2.value : '';
        const selectedAction = submitter.id === 'doaction2'
            ? (action2Value !== '-1' ? action2Value : actionValue)
            : (actionValue !== '-1' ? actionValue : action2Value);

        if (['purge', 'request', 'exclude', 'include'].indexOf(selectedAction) === -1) {
            e.preventDefault();
            fastpixelDisplayMessage(fastpixel_backend.bulk_action_text, 'warning');
            return;
        }

        if (form.querySelector('input[name="rid[]"]:checked')) {
            return;
        }

        e.preventDefault();
        fastpixelDisplayMessage(fastpixel_backend.bulk_select_text, 'warning');
    }, true);

    //ajax cache reset
    jQuery('.fastpixel-website-accelerator-wrap').on('click', 'a.fastpixel-purge-single', function (e) {
        e.preventDefault();
        const id = jQuery(this).data('id');
        if (id) {
            fastpixelRequestCache(id, fastpixel_backend_status.type, fastpixel_backend_status.selected_of_type);
        }
    });
    //ajax cached files deletion
    jQuery('.fastpixel-website-accelerator-wrap').on('click', 'a.fastpixel-delete-cached-files-single', function (e) {
        e.preventDefault();
        const id = jQuery(this).data('id');
        if (id) {
            fastpixelRequestDeleteCached(id, fastpixel_backend_status.type, fastpixel_backend_status.selected_of_type);
        }
    });

    function fastpixelRequestCache(id, type, selected_of_type) {
        if (!id || !type || !selected_of_type || fastpixel_cache_request_in_progress) {
            return false;
        }
        const data = {
            action: 'fastpixel_purge_cache',
            nonce: fastpixel_backend.nonce,
            id: id,
            type: type,
            selected_of_type: selected_of_type,
            extra_params: fastpixel_backend_status.extra_params
        };
        let original;

        jQuery.ajax({
            url: fastpixel_backend.ajax_url,
            method: 'POST',
            dataType: 'JSON',
            data: data,
            beforeSend: function () {
                fastpixel_cache_request_in_progress = true;
                original = updatePostRow({id: id, display_loader: true});
            },
            success: function (response) {
                if (!jQuery.isEmptyObject(response.item)) {
                    const row = { ...{ id: id }, ...response.item};
                    updatePostRow(row);
                } else {
                    updatePostRow({ ...{ id: id, display_loader: false }, ...original});
                }
                fastpixelDisplayMessage(response.statusText, response.status);
            },
            error: function (err) {
                updatePostRow({ ...{ id: id, display_loader: false }, ...original });
                fastpixelDisplayMessage(err.statusText);
            },
            complete: function () {
                fastpixel_cache_request_in_progress = false;
            }
        });
    }

    function fastpixelRequestDeleteCached(id, type, selected_of_type) {
        if (!id || !type || !selected_of_type || fastpixel_delete_cached_request_in_progress) {
            return false;
        }
        const data = {
            action: 'fastpixel_delete_cached_files',
            nonce: fastpixel_backend.nonce,
            id: id,
            type: type,
            selected_of_type: selected_of_type,
            extra_params: fastpixel_backend_status.extra_params
        };
        let original;

        jQuery.ajax({
            url: fastpixel_backend.ajax_url,
            method: 'POST',
            dataType: 'JSON',
            data: data,
            beforeSend: function () {
                fastpixel_delete_cached_request_in_progress = true;
                original = updatePostRow({ id: id, display_loader: true });
            },
            success: function (response) {
                if (response.status == 'success' && !jQuery.isEmptyObject(response.item)) {
                    const row = { ...{ id: id }, ...response.item };
                    updatePostRow(row);
                } else {
                    updatePostRow({ ...{ id: id, display_loader: false }, ...original });
                }
                fastpixelDisplayMessage(response.statusText, response.status);
            },
            error: function (err) {
                updatePostRow({ ...{ id: id, display_loader: false }, ...original });
                fastpixelDisplayMessage(err.statusText);
            },
            complete: function () {
                fastpixel_delete_cached_request_in_progress = false;
            }
        });
    }

    // Server rejected the request because the cache_status nonce expired (long-open admin tabs).
    function fastpixelIsInvalidNonce(response) {
        return !!(response && response.code === 'invalid_nonce');
    }

    let fastpixel_nonce_notice_shown = false;
    function fastpixelNoticeExpiredNonce(message) {
        if (fastpixel_nonce_notice_shown) {
            return;
        }
        fastpixel_nonce_notice_shown = true;
        fastpixelDisplayMessage(message, 'warning');
    }

    function fastpixelCacheStatuses(ids, type, selected_of_type) {
        if (!ids || !Array.isArray(ids)) {
            return false;
        }
        const data = {
            action: 'fastpixel_cache_statuses',
            nonce: fastpixel_backend.nonce,
            ids: ids,
            type: type,
            selected_of_type: selected_of_type,
            extra_params: fastpixel_backend_status.extra_params
        };

        jQuery.ajax({
            url: fastpixel_backend.ajax_url,
            method: 'POST',
            dataType: 'JSON',
            data: data,
            success: function (response) {
                if (response.status == 'success' && !jQuery.isEmptyObject(response.items)) {
                    jQuery.each(response.items, function(id, data) {
                        const row = {...{ id: id }, ...data};
                        updatePostRow(row);
                    });
                } else if (fastpixelIsInvalidNonce(response)) {
                    fastpixelNoticeExpiredNonce(response.statusText);
                } else {
                    fastpixelDisplayMessage(response.statusText, response.status);
                }
            },
            error: function (err) {
                fastpixelDisplayMessage(err.statusText);
            }
        });
        return true;
    }

    function fastpixelUpdateHomepagePerformance(performanceDisplay) {
        const container = jQuery('.fastpixel-homepage-performance-result').first();
        const panel = jQuery('#fastpixel-speedometer-panel');
        const topPanels = jQuery('.fastpixel-top-panels');
        if (container.length < 1 || typeof performanceDisplay === 'undefined') {
            return false;
        }

        const currentSignature = fastpixelGetHomepagePerformanceSignature(container);
        const nextSignature = fastpixelGetHomepagePerformanceSignatureFromHtml(performanceDisplay);

        if (nextSignature !== '' && currentSignature !== '' && currentSignature === nextSignature) {
            fastpixelSyncHomepagePerformanceState(container, performanceDisplay);
            return true;
        }

        if (typeof performanceDisplay === 'string' && typeof container.html() === 'string' && container.html().trim() === performanceDisplay.trim()) {
            return true;
        }

        container.html(performanceDisplay);

        if (panel.length > 0) {
            // The cell wrapper is always present, so checking for a non-empty string would
            // always be true. Use the signature, which is empty when there is no actual
            // speedometer widget (no .circle[data-target-score]) inside the response.
            const hasContent = nextSignature !== '';
            if (hasContent) {
                panel.show();
                topPanels.removeClass('fastpixel-no-speedometer');
            } else {
                panel.hide();
                topPanels.addClass('fastpixel-no-speedometer');
            }
        }

        fastpixelAnimateHomepagePerformance(container);
        return true;
    }

    function fastpixelRefreshHomepagePerformance(triggerPendingTest = true) {
        const container = jQuery('.fastpixel-homepage-performance-result').first();
        if (container.length < 1 || fastpixel_performance_request_in_progress || fastpixel_performance_refresh_in_progress) {
            return false;
        }

        jQuery.ajax({
            url: fastpixel_backend.ajax_url,
            method: 'POST',
            dataType: 'JSON',
            data: {
                action: 'fastpixel_get_homepage_performance',
                nonce: fastpixel_backend.nonce
            },
            beforeSend: function () {
                fastpixel_performance_refresh_in_progress = true;
            },
            success: function (response) {
                if (response.status === 'success' && response.performance_display) {
                    fastpixelUpdateHomepagePerformance(response.performance_display);
                    if (triggerPendingTest) {
                        window.setTimeout(function () {
                            fastpixelMaybeRunPendingPerformanceTests();
                        }, 300);
                    }
                } else if (fastpixelIsInvalidNonce(response)) {
                    fastpixelNoticeExpiredNonce(response.statusText);
                }
            },
            complete: function () {
                fastpixel_performance_refresh_in_progress = false;
            }
        });
        return true;
    }

    function fastpixelMaybeRunPendingPerformanceTests() {
        if (fastpixel_performance_request_in_progress || fastpixel_performance_refresh_in_progress) {
            return;
        }

        const container = jQuery('.fastpixel-homepage-performance-result').first();
        if (container.length < 1) {
            return;
        }

        const cell = container.find('.fastpixel-performance-cell').filter(function () {
            return jQuery(this).data('state') === 'pending';
        }).first();

        if (cell.length < 1) {
            return;
        }

        const url = cell.data('url');
        if (!url) {
            return;
        }

        jQuery.ajax({
            url: fastpixel_backend.ajax_url,
            method: 'POST',
            dataType: 'JSON',
            data: {
                action: 'fastpixel_run_performance_test',
                nonce: fastpixel_backend.nonce,
                url: url
            },
            beforeSend: function () {
                fastpixel_performance_request_in_progress = true;
                cell.attr('data-state', 'running');
            },
            success: function (response) {
                if (response.status === 'success' && response.performance_display) {
                    fastpixelUpdateHomepagePerformance(response.performance_display);
                } else if (fastpixelIsInvalidNonce(response)) {
                    fastpixelNoticeExpiredNonce(response.statusText);
                } else if (response.statusText) {
                    fastpixelDisplayMessage(response.statusText, response.status);
                }
            },
            error: function (err) {
                fastpixelDisplayMessage(err.statusText);
            },
            complete: function () {
                fastpixel_performance_request_in_progress = false;
                window.setTimeout(function () {
                    fastpixelRefreshHomepagePerformance();
                }, 1000);
            }
        });
    }
    
    //checking cache status 30 secs
    if (jQuery('.fastpixel-website-accelerator-wrap input[name="rid[]"').length > 0) {
        setInterval(function() {
            let ids = jQuery('input[name="rid[]"').map(function() { return jQuery(this).val(); }).get();
            if (ids.length > 0 && typeof(fastpixel_backend_status.type) != 'undefined') {
                let result = fastpixelCacheStatuses(ids, fastpixel_backend_status.type, fastpixel_backend_status.selected_of_type);
            }
        }, 30000);
    }

    if (jQuery('.fastpixel-homepage-performance-result').length > 0) {
        fastpixelAnimateHomepagePerformance(jQuery('.fastpixel-homepage-performance-result').first());
        setTimeout(function () {
            fastpixelRefreshHomepagePerformance(false);
        }, 1000);
        setInterval(function () {
            const container = jQuery('.fastpixel-homepage-performance-result').first();
            const cell = container.find('.fastpixel-performance-cell').first();
            const state = cell.length ? cell.data('state') : '';
            if (state === 'pending' || state === 'running') {
                fastpixelRefreshHomepagePerformance(false);
            }
        }, 30000);
    }

    // API key change handling
    jQuery('.fastpixel-website-accelerator-wrap').on('click', '.fastpixel-change-key-btn', function () {
        const wrapper = jQuery(this).closest('.fastpixel-account-panel-content');
        wrapper.find('.fastpixel-api-key-display').hide();
        wrapper.find('.fastpixel-api-key-edit').show();
        wrapper.find('.fastpixel-api-key-input').val('').focus();
        wrapper.find('.fastpixel-api-key-message').hide().text('');
    });

    jQuery('.fastpixel-website-accelerator-wrap').on('click', '.fastpixel-cancel-key-btn', function () {
        const wrapper = jQuery(this).closest('.fastpixel-account-panel-content');
        wrapper.find('.fastpixel-api-key-edit').hide();
        wrapper.find('.fastpixel-api-key-display').show();
        wrapper.find('.fastpixel-api-key-message').hide().text('');
    });

    jQuery('.fastpixel-website-accelerator-wrap').on('click', '.fastpixel-save-key-btn', function () {
        const btn = jQuery(this);
        const wrapper = btn.closest('.fastpixel-account-panel-content');
        const input = wrapper.find('.fastpixel-api-key-input');
        const msg = wrapper.find('.fastpixel-api-key-message');
        const apiKey = input.val();

        if (!apiKey || apiKey.trim() === '') {
            msg.show().text(fastpixel_backend.api_key_empty_text);
            return;
        }

        btn.prop('disabled', true);
        msg.hide().text('');

        jQuery.ajax({
            url: fastpixel_backend.ajax_url,
            method: 'POST',
            dataType: 'JSON',
            data: {
                action: 'fastpixel_validate_key',
                nonce: fastpixel_backend.validate_key_nonce,
                api_key: apiKey,
            },
            success: function (response) {
                if (response.success) {
                    window.location.reload();
                } else {
                    wrapper.find('.fastpixel-api-key-edit').hide();
                    wrapper.find('.fastpixel-api-key-display').show();
                    const errorMsg = response.data && response.data.message ? response.data.message : fastpixel_backend.api_key_invalid_text;
                    fastpixelDisplayMessage(errorMsg, 'error');
                }
            },
            error: function () {
                wrapper.find('.fastpixel-api-key-edit').hide();
                wrapper.find('.fastpixel-api-key-display').show();
                fastpixelDisplayMessage(fastpixel_backend.api_key_error_text, 'error');
            },
            complete: function () {
                btn.prop('disabled', false);
            }
        });
    });

    function fastpixelDisplayMessage(message, type) {
        if (window.fastpixelNoticeCenter && typeof window.fastpixelNoticeCenter.show === 'function') {
            window.fastpixelNoticeCenter.show({
                message: message,
                type: type || 'error',
                autoDismiss: true
            });
            return;
        }

        let notice_type;
        switch(type) {
            case 'warning':
                notice_type = 'notice-warning';
                break;
            case 'success':
                notice_type = 'notice-success';
                break;
            case 'notice':
                notice_type = 'notice-info';
                break;
            case 'error':
            default:
                notice_type = 'notice-error';
        }

        if (jQuery('#fastpixel-js-notice').length > 0) {
            jQuery('#fastpixel-js-notice').remove();
        }

        const msg = jQuery('<div id="fastpixel-js-notice" class="notice ' + notice_type + '"><p><strong>FastPixel Website Accelerator:</strong> ' + message + '</p></div>');
        jQuery('hr.wp-header-end').after(msg);

        window.setTimeout(function () {
            if (jQuery('#fastpixel-js-notice').length > 0) {
                jQuery('#fastpixel-js-notice').fadeOut(500);
            }
        }, 3000);
    }

    function normalizeRowActions(actions) {
        if (!actions || actions.length < 1) {
            return;
        }
        const spans = actions.children('span');
        spans.each(function () {
            jQuery(this).contents().filter(function () {
                return this.nodeType === 3 && jQuery.trim(this.nodeValue) === '|';
            }).remove();
        });
        const orderedSpans = spans.toArray();
        actions.empty();
        orderedSpans.forEach(function (el, index) {
            actions.append(el);
            if (index < orderedSpans.length - 1) {
                actions.append(document.createTextNode(' | '));
            }
        });
    }

    function updatePostRow(data) {
        //checking input data
        if (typeof(data) !== 'object' || jQuery.isEmptyObject(data) || data == null) {
            return false;
        }
        //checking item id
        if (!data.id || (!parseInt(data.id) && data.id != 'homepage')) {
            return false;
        } else {
            data.id = data.id != 'homepage' ? parseInt(data.id) : data.id;
        }
        //default params
        let row = {
            display_loader: false,
            status_display: false,
            status: false
        };
        //merging settings
        row = {...row, ...data};

        let original = { status: '', status_display: ''};
        const id_input = jQuery('input[name="rid[]"]').filter(function () {
            return this.value == row.id;
        });
        if (id_input) {
            const tr = jQuery(id_input).parents('tr');
            original.status = id_input.data('status');
            if (tr) {
                //displaying html status
                const cache_column = jQuery(tr).children('td.cache_status');
                original.status_display = jQuery(cache_column).html();
                //displaying loader
                if (row.display_loader == true) {
                    jQuery(cache_column).fadeOut(150, function () {
                        jQuery(cache_column).html('<div class="loader"></div>').fadeIn(150);
                        id_input.data('status', 'loader');
                    });
                    return original;
                } else 
                if (row.status != original.status) {
                    //setting new status to input and displaying new html status
                    jQuery(cache_column).fadeOut(150, function () {
                        id_input.data('status', row.status);
                        jQuery(cache_column).html(row.status_display).fadeIn(150);
                    });

                    //displaying/hiding post buttons
                    const actions = jQuery(tr).children('td.url').children('.row-actions');
                    //first we need to check "cache" link
                    if (row.status == 'excluded') {
                        const prev_el = actions.find('span.purge_cache').prev();
                        actions.find('span.purge_cache').remove();
                        prev_el.html(prev_el.children('a'));
                    } else {
                        let cache_btn_text = '';
                        if (row.status == 'cached') {
                            cache_btn_text = fastpixel_backend.purge_cache_text;
                        } else {
                            cache_btn_text = fastpixel_backend.cache_now_text;
                        }
                        if (actions.find('span.purge_cache').length > 0) {
                            actions.find('span.purge_cache').children('a').text(cache_btn_text);
                        } else {
                            actions.append(jQuery('<span class="purge_cache"></span>').append(jQuery('<a class="fastpixel-purge-single" href="' + fastpixel_backend_status.purge_link + row.id + '" data-id="' + row.id + '"></a>').append(cache_btn_text)));
                        }
                    }

                    //then we need to check "delete cached files" link
                    if (row.status == 'stale' && actions.find('span.delete_cached').length < 1) {
                        actions.append(jQuery('<span class="delete_cached"></span>').append(jQuery('<a class="fastpixel-delete-cached-files-single" href="' + fastpixel_backend_status.delete_cached_link + row.id + '" data-id="' + row.id + '"></a>').append(fastpixel_backend.delete_cached_files_text)));
                    } else if (row.status !== 'stale') {
                        actions.find('span.purge_cache').html(actions.find('span.purge_cache').children('a'));
                        actions.find('span.delete_cached').remove();
                    }
                    normalizeRowActions(actions);
                }
            }
        }
    }

    //diagnostics page
    function activate_deactivate_plugin(plugin_id = 0, spinner = false, deactivate_text = false) {
        if (plugin_id == 0) {
            return false;
        }
        if (spinner) {
            jQuery('.fastpixel-website-accelerator-wrap #plugin-action-' + plugin_id + ' span.deactivate-text').after('<span class="spinner-loader queued-loader"></span>');
        } else {
            jQuery('.fastpixel-website-accelerator-wrap #plugin-action-' + plugin_id + ' .spinner-loader').remove();
        }
        if (deactivate_text) {
            jQuery('.fastpixel-website-accelerator-wrap #plugin-action-' + plugin_id + ' span.deactivate-text').show();
        } else {
            jQuery('.fastpixel-website-accelerator-wrap #plugin-action-' + plugin_id + ' span.deactivate-text').hide();
        }
    }
    let dr_in_progress = false;
    jQuery('.fastpixel-website-accelerator-wrap').on('click', '.plugin-deactivation-btn', function (e) {
        e.preventDefault();
        if (dr_in_progress) {
            return;
        }
        const plugin_id = jQuery(this).data('plugin-id');
        const data = {
            action: 'fastpixel_deactivate_plugin',
            security: fastpixel_backend.deactivate_plugin_nonce,
            plugin_file: jQuery(this).data('plugin-file')
        };
        jQuery.ajax({
            type: "POST",
            url: fastpixel_backend.ajax_url,
            data: data,
            dataType: "JSON",
            beforeSend: function () {
                dr_in_progress = true;
                activate_deactivate_plugin(plugin_id, true, false);
            },
            success: function (response) {
                if (response.data.deactivated) {
                    jQuery('.fastpixel-website-accelerator-wrap #plugin-action-' + plugin_id).html('<strong class="passed">' + fastpixel_backend.deactivate_plugin_text +'</strong>');
                } else {
                    activate_deactivate_plugin(plugin_id, false, true);
                }
            },
            error: function (response) {
                activate_deactivate_plugin(plugin_id, false, true);
            },
            complete: function (xhr, status) {
                dr_in_progress = false;
            }
        });
    });


    function options_changed() {
        if (typeof (fastpixel_presets) == "undefined") {
            return false;
        }
        jQuery('.fastpixel-presets-box').removeClass('active');
        const presets = Object.keys(fastpixel_presets);
        let preset_matched = false;
        presets.forEach(function (preset_id) {
            const preset_fields = Object.keys(fastpixel_presets[preset_id]);
            let match = true;
            preset_fields.forEach(function (field_name) {
                const field = jQuery('[name=' + field_name + "]");
                let field_value;
                switch (field.get(0).type) {
                    case 'checkbox':
                        field_value = field.get(0).checked ? true : false;
                        break;
                    case 'radio':
                        if (typeof(field) == 'object') {
                            jQuery.each(field, function (i, f) {
                                const fld = jQuery(f);
                                if (fld.prop('checked') == true) {
                                    field_value = fld.val();
                                    return;
                                }
                            });
                        }
                        break;
                    default:
                        field_value = field.val();
                        break;
                }
                if (fastpixel_presets[preset_id] && typeof fastpixel_presets[preset_id][field_name] !== 'undefined' && field_value != fastpixel_presets[preset_id][field_name]) {
                    match = false;
                    return;
                }
            });
            if (match) {
                preset_matched = preset_id;
                return;
            }
        });
        if (preset_matched) {
            jQuery('.fastpixel-presets-box.' + preset_matched).addClass('active');
        } 
    }

    function preset_changed(selected_preset) {
        jQuery('.fastpixel-presets-box').removeClass('active');
        jQuery('.fastpixel-presets-box.' + selected_preset).addClass('active');
        const preset_fields = Object.keys(fastpixel_presets[selected_preset]);
        preset_fields.forEach(function (field_name) {
            const field = jQuery('[name=' + field_name + ']');
            switch (field.get(0).type) {
                case 'checkbox': 
                    field.get(0).checked = fastpixel_presets[selected_preset][field_name] ? true : false;
                    break;
                case 'radio': 
                    if (typeof(field) == 'object') {
                        jQuery.each(field, function (i, f) {
                            const fld = jQuery(f);
                            if (fld.val() == fastpixel_presets[selected_preset][field_name]) {
                                fld.prop('checked', true);
                            }
                        });
                    }
                    break;
                default: 
                    field.val(fastpixel_presets[selected_preset][field_name]);
                    break;
            }
            field.trigger('fastpixelChange');
        });
        return true;
    }

    //settings presets
    if (typeof(fastpixel_preset_settings) != "undefined") {
        jQuery('.fastpixel-presets-box .apply-preset').on('click', function (e) {
            e.preventDefault();
            const selected_preset = jQuery(this).data('preset');
            if (jQuery('.fastpixel-presets-box.' + selected_preset).hasClass('active')) {
                return false;
            }
            if (preset_changed(selected_preset)) {
                const form = document.getElementById('fastpixel-settings-form');
                form.submit();
            }

        });

        fastpixel_preset_settings.forEach(element => {
            jQuery('#'+element).on('change', options_changed);
        });

        options_changed();
    }

    //Speculation Rules
    function fastpixelOnSpeculationRulesChange(disable = true) {
        if (disable) {
            jQuery('#fastpixel_speculation_rules-container').find('.fastpixel-fadein-options').slideUp(300);
        } else {
            jQuery('#fastpixel_speculation_rules-container').find('.fastpixel-fadein-options').slideDown(300);
        }
    }
    const fastpixel_speculation_rules_checkbox = jQuery('#fastpixel_speculation_rules');
    if (fastpixel_speculation_rules_checkbox.length > 0) {
        fastpixel_speculation_rules_checkbox.on('fastpixelChange', function () {
            fastpixelOnSpeculationRulesChange(jQuery(this).prop('checked') ? false : true);
        });
        fastpixel_speculation_rules_checkbox.on('change', function () {
            jQuery(this).trigger('fastpixelChange');
        });
        fastpixel_speculation_rules_checkbox.trigger('fastpixelChange');
    }

    //EXPIRED auto delete
    function fastpixelOnExpiredCleanupChange(disable = true) {
        if (disable) {
            jQuery('#fastpixel_expired_cleanup-container').find('.fastpixel-fadein-options').slideUp(300);
        } else {
            jQuery('#fastpixel_expired_cleanup-container').find('.fastpixel-fadein-options').slideDown(300);
        }
    }
    const fastpixel_expired_cleanup_checkbox = jQuery('#fastpixel_expired_cleanup');
    if (fastpixel_expired_cleanup_checkbox.length > 0) {
        fastpixel_expired_cleanup_checkbox.on('fastpixelChange', function () {
            fastpixelOnExpiredCleanupChange(jQuery(this).prop('checked') ? false : true);
        });
        fastpixel_expired_cleanup_checkbox.on('change', function () {
            jQuery(this).trigger('fastpixelChange');
        });
        fastpixel_expired_cleanup_checkbox.trigger('fastpixelChange');
    }

    //Vary Cache
    function fastpixelOnVaryCacheChange(disable = true) {
        const varyCacheContainer = jQuery('#fastpixel_vary_cache-container').find('.fastpixel-fadein-options');
        const varyCacheTextarea = jQuery('textarea[name="fastpixel_vary_cache_cookies"]');
        if (disable) {
            varyCacheContainer.slideUp(300);
            varyCacheTextarea.attr('disabled', 'disabled');
        } else {
            varyCacheContainer.slideDown(300);
            varyCacheTextarea.removeAttr('disabled');
        }
    }
    const fastpixel_vary_cache_checkbox = jQuery('#fastpixel_vary_cache');
    if (fastpixel_vary_cache_checkbox.length > 0) {
        fastpixel_vary_cache_checkbox.on('fastpixelChange', function () {
            fastpixelOnVaryCacheChange(jQuery(this).prop('checked') ? false : true);
        });
        fastpixel_vary_cache_checkbox.on('change', function () {
            jQuery(this).trigger('fastpixelChange');
        });
        fastpixel_vary_cache_checkbox.trigger('fastpixelChange');
    }

    //Params exclusions & registered parameters
    function fastpixelOnParamsExcludeAllChange(disable = true) {
        if (disable) {
            jQuery('[data-depends-on="fastpixel-exclude-all-params"]').attr('readonly', 'readonly');
        } else {
            jQuery('[data-depends-on="fastpixel-exclude-all-params"]').removeAttr('readonly');
        }
    }

    function fastpixelOnRegisteredParamsToggle(ignoreUnregisteredChecked) {
        const group = jQuery('#fastpixel_exclude_all_params-container .fastpixel-registered-params-group');
        if (!group.length) {
            return;
        }
        if (ignoreUnregisteredChecked) {
            group.stop(true, true).slideDown(300);
        } else {
            group.stop(true, true).slideUp(300);
        }
    }
    const fastpixel_exclude_all_params_checkbox = jQuery('#fastpixel_exclude_all_params');
    if (fastpixel_exclude_all_params_checkbox.length > 0) {
        fastpixel_exclude_all_params_checkbox.on('fastpixelChange', function () {
            const checked = jQuery(this).prop('checked');
            fastpixelOnParamsExcludeAllChange(checked ? true : false, jQuery(this).data('depends-action') == "readonly" ? false : true);
            fastpixelOnRegisteredParamsToggle(checked);
        });
        fastpixel_exclude_all_params_checkbox.on('change', function () {
            jQuery(this).trigger('fastpixelChange');
        });
        fastpixel_exclude_all_params_checkbox.trigger('fastpixelChange');
    }

    //post types exclusions
    const fastpixelPostTypesSelect = document.getElementById('fastpixel_exclude_post_types_list');
    const fastpixelExcludedPostTypesSelect = document.getElementById('fastpixel_excluded_post_types');
    const fastpixelMoveRightBtn = document.getElementById('fastpixel-exclude-post-types-move-right');
    const fastpixelMoveLeftBtn = document.getElementById('fastpixel-exclude-post-types-move-left');
    function fastpixelMoveOptions(fromSelect, toSelect) {
        const selectedOptions = Array.from(fromSelect.options).filter(opt => opt.selected);
        selectedOptions.forEach(option => {
            const exists = Array.from(toSelect.options).some(o => o.value === option.value);
            if (!exists) {
                const newOption = new Option(option.text, option.value);
                toSelect.add(newOption);
            }
            fromSelect.remove(option.index);
        });
    }
    if (fastpixelMoveRightBtn != null && fastpixelMoveLeftBtn != null) {
        fastpixelMoveRightBtn.addEventListener('click', (e) => {
            e.preventDefault();
            fastpixelMoveOptions(fastpixelPostTypesSelect, fastpixelExcludedPostTypesSelect);
        });
        fastpixelMoveLeftBtn.addEventListener('click', (e) => {
            e.preventDefault();
            fastpixelMoveOptions(fastpixelExcludedPostTypesSelect, fastpixelPostTypesSelect);
        });
    }
    const fastpixelSettingsForm = document.getElementById('fastpixel-settings-form');
    if (fastpixelSettingsForm != null) {
        fastpixelSettingsForm.addEventListener('submit', function () {
            const select = document.getElementById('fastpixel_excluded_post_types');
            const options_count = select.options.length;
            for (var i = 0; i < options_count; i++) {
                select.options[i].selected = true;
            }
        });
    }

    //mobile menu
    jQuery('.fastpixel-mobile-header-menu').on('click', function (e) {
        e.preventDefault();
        if (jQuery(this).hasClass('opened')) {
            jQuery(this).removeClass('opened').addClass('closed'); //top menu
            jQuery('article.fastpixel-settings menu').removeClass('opened').addClass('closed'); //menu
        } else {
            jQuery(this).removeClass('closed').addClass('opened'); //top menu
            jQuery('article.fastpixel-settings menu').removeClass('closed').addClass('opened'); //menu
        }
    });

    /**
     * FastPixel Statistics Page
     */
    // Initialization
    if (jQuery('.fastpixel-website-accelerator-statistics').length > 0) {
        initCharts();
        setupEventListeners();
    };

    /**
    * Initialize the charts
    */
    function initCharts() {
        // Get data from page inline script if exists
        if (typeof(fastpixel_backend_stats) != 'undefined' && typeof(fastpixel_backend_stats.data) != 'undefined') {
            renderDailyChart(fastpixel_backend_stats.data.daily);
            renderHourlyChart(fastpixel_backend_stats.data.hourly);
        } else {
            // Fetch data from the REST API
            jQuery.ajax({
                url: fastpixel_backend.stats_url,
                method: 'GET',
                beforeSend: function (xhr) {
                    xhr.setRequestHeader('X-WP-Nonce', fastpixel_backend.stats_nonce);
                },
                success: function (response) {
                    renderDailyChart(response.daily);
                    renderHourlyChart(response.hourly);
                },
                error: function (error) {
                    console.error('Error fetching stats:', error);
                }
            });
        }
    }

    /**
    * Set up event listeners
    */
    function setupEventListeners() {
        // Reset stats button
        jQuery('#fastpixel-reset-stats').on('click', function () {
            if (confirm('Are you sure you want to reset all cache statistics? This action cannot be undone.')) {
                resetStats();
            }
        });
    }

    /**
    * Reset all statistics
    */
    function resetStats() {
        jQuery.ajax({
            url: fastpixel_backend.stats_reset_url,
            method: 'POST',
            beforeSend: function (xhr) {
                xhr.setRequestHeader('X-WP-Nonce', fastpixel_backend.stats_nonce);
            },
            success: function (response) {
                if (response.success) {
                    window.location.reload();
                } else {
                    alert('Failed to reset stats. Please try again.');
                }
            },
            error: function (error) {
                console.error('Error resetting stats:', error);
                alert('Failed to reset stats. Please try again.');
            }
        });
    }

    function getDataSets(hits, misses) {
        var cache_hits_text, cache_misses_text;
        if (typeof (fastpixel_backend_stats) == 'undefined' || typeof (fastpixel_backend_stats.cache_hits_text) == 'undefined') {
            cache_hits_text = 'Cache Hits';
        } else {
            cache_hits_text = fastpixel_backend_stats.cache_hits_text;
        }
        if (typeof (fastpixel_backend_stats) == 'undefined' || typeof (fastpixel_backend_stats.cache_misses_text) == 'undefined') {
            cache_misses_text = 'Cache Misses';
        } else {
            cache_misses_text = fastpixel_backend_stats.cache_misses_text;
        }
        return [
        {
            label: cache_hits_text,
            data: hits,
            borderColor: 'rgba(54, 162, 235, 1)',
            backgroundColor: 'rgba(54, 162, 235, 0.2)',
            tension: 0.4
        }, {
            label: cache_misses_text,
            data: misses,
            borderColor: 'rgba(255, 99, 132, 1)',
            backgroundColor: 'rgba(255, 99, 132, 0.2)',
            tension: 0.4
        }
        ];
    }

    /**
    * Render the daily stats chart
    */
    function renderDailyChart(dailyData) {
        if (!dailyData || Object.keys(dailyData).length === 0) {
            return;
        }
        if (Object.keys(dailyData).length <= 1) {
            const first = new Date(Object.keys(dailyData)[0]);
            const previous = new Date(first);
            previous.setDate(first.getDate() - 1);
            const yyyy = previous.getFullYear();
            const mm = String(previous.getMonth() + 1).padStart(2, '0');
            const dd = String(previous.getDate()).padStart(2, '0');

            const formatted_previous = `${yyyy}-${mm}-${dd}`;
            dailyData[formatted_previous] = {
                hits: 0, misses: 0
            };
        }

        const dates = Object.keys(dailyData).sort();
        const hits = [];
        const misses = [];
        
        dates.forEach(function (date) {
            hits.push(dailyData[date].hits || 0);
            misses.push(dailyData[date].misses || 0);
        });

        const formattedDates = dates.map(function (date) {
            const d = new Date(date);
            return d.toLocaleDateString();
        });

        const ctx = document.getElementById('fastpixel-daily-chart').getContext('2d');
        new Chart(ctx, {
            type: 'line',
            data: {
                labels: formattedDates,
                datasets: getDataSets(hits, misses)
            },
            options: {
                responsive: true,
                interaction: {
                    mode: 'index',
                    intersect: false
                },
                scales: {
                    y: {
                        beginAtZero: true
                    }
                }
            }
        });
    }

    /**
    * Render the hourly stats chart
    */
    function renderHourlyChart(hourlyData) {
        if (!hourlyData || Object.keys(hourlyData).length === 0) {
            return;
        }

        if (Object.keys(hourlyData).length <= 1) {
            const last_hour = new Date(Object.keys(hourlyData)[0]);
            last_hour.setHours(last_hour.getHours() - 1); 

            const yyyy = last_hour.getFullYear();
            const mm = String(last_hour.getMonth() + 1).padStart(2, '0');
            const dd = String(last_hour.getDate()).padStart(2, '0');
            const hh = String(last_hour.getHours()).padStart(2, '0');
            const mi = String(last_hour.getMinutes()).padStart(2, '0');
            const ss = String(last_hour.getSeconds()).padStart(2, '0');

            const formatted_last_hour = `${yyyy}-${mm}-${dd} ${hh}:${mi}:${ss}`;

            hourlyData[formatted_last_hour] = {
                hits: 0, misses: 0
            };
        }

        const hours = Object.keys(hourlyData).sort();
        const hits = [];
        const misses = [];

        hours.forEach(function (hour) {
            hits.push(hourlyData[hour].hits || 0);
            misses.push(hourlyData[hour].misses || 0);
        });

        const formattedHours = hours.map(function (hour) {
            return hour;
        });

        const ctx = document.getElementById('fastpixel-hourly-chart').getContext('2d');
        new Chart(ctx, {
            type: 'line',
            data: {
                labels: formattedHours,
                datasets: getDataSets(hits, misses)
            },
            options: {
                responsive: true,
                interaction: {
                    mode: 'index',
                    intersect: false
                },
                scales: {
                    y: {
                        beginAtZero: true
                    }
                }
            }
        });
    }
});
