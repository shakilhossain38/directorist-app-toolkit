jQuery(function ($) {
    var config = window.directoristAppToolkitNotifications;
    var $form = $('#directorist-app-notification-form');

    if (!$form.length || !config) {
        return;
    }

    var $status = $('#directorist-notification-status');

    function updateStatus() {
        $.post(config.ajaxUrl, {action: config.statusAction, nonce: config.statusNonce})
            .done(function (response) {
                if (!response.success || !response.data.id) {
                    return;
                }

                var job = response.data;
                $status.find('strong').text(job.title);
                $status.find('[data-status-message]').text(job.message);
                $form.find('[name="previous_id"]').val(job.id);

                if (job.pending) {
                    setTimeout(updateStatus, 5000);
                }
            })
            .fail(function (request) {
                if (request.status === 0 || request.status >= 500) {
                    setTimeout(updateStatus, 10000);
                }
            });
    }

    if ($status.data('pending')) {
        setTimeout(updateStatus, 3000);
    }

    var $audience = $('#directorist-notification-audience');
    var $rows = $form.find('[data-notification-audience]');
    function bindUserPicker($picker) {
        var $search = $picker.find('[role="combobox"]');
        var $results = $picker.find('[role="listbox"]');
        var $feedback = $picker.find('[data-user-feedback]');
        var $selected = $picker.find('[data-selected-users]');
        var $ids = $picker.find('[name="recipient_ids"]');
        var chosen = new Map();
        $selected.children('[data-user-id]').each(function () {
            chosen.set($(this).attr('data-user-id'), $(this).text());
        });
        var timer;
        var pendingSearch;
        var activeIndex = -1;

        function updateUsers() {
            $ids.val(Array.from(chosen.keys()).join(',')).trigger('change');
            $selected.empty();
            chosen.forEach(function (label, id) {
                var $remove = $('<button>', {type: 'button', class: 'button-link', text: config.remove});
                $remove.attr('aria-label', config.remove + ' ' + label);
                $remove.on('click', function () {
                    chosen.delete(id);
                    updateUsers();
                    $search.trigger('focus');
                });
                $selected.append($('<li>').text(label + ' ').append($remove));
            });
        }

        function closeResults() {
            clearTimeout(timer);
            if (pendingSearch) {
                pendingSearch.abort();
                pendingSearch = null;
            }
            activeIndex = -1;
            $results.empty().prop('hidden', true);
            $search.attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
            $feedback.empty();
        }

        function chooseUser($option) {
            chosen.set($option.attr('data-user-id'), $option.text());
            updateUsers();
            $search.val('');
            closeResults();
            $search.trigger('focus');
        }

        $search.on('input', function () {
            var term = $search.val().trim();
            closeResults();

            if (term.length < 2) {
                return;
            }

            timer = setTimeout(function () {
                pendingSearch = $.post(config.ajaxUrl, {action: config.action, nonce: config.nonce, term: term})
                    .done(function (response) {
                        if (!response.success) {
                            $feedback.text(config.error);
                            return;
                        }
                        var users = response.data.filter(function (user) {
                            return !chosen.has(String(user.id));
                        });
                        if (!users.length) {
                            $feedback.text(config.none);
                            return;
                        }
                        users.forEach(function (user) {
                            $results.append($('<li>', {
                                id: $results.attr('id') + '-' + user.id,
                                role: 'option',
                                'aria-selected': 'false',
                                'data-user-id': user.id,
                                text: user.label
                            }));
                        });
                        $results.prop('hidden', false);
                        $search.attr('aria-expanded', 'true');
                        $feedback.text(config.matches);
                    })
                    .fail(function (_, status) {
                        if (status !== 'abort') {
                            $feedback.text(config.error);
                        }
                    });
            }, 250);
        });

        $search.on('focus', function () {
            if ($search.val().trim().length >= 2) {
                $search.trigger('input');
            }
        }).on('blur', closeResults).on('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                closeResults();
                return;
            }

            var $options = $results.children();
            if (event.key === 'Enter') {
                event.preventDefault();
                if (activeIndex >= 0) {
                    chooseUser($options.eq(activeIndex));
                }
                return;
            }

            if (!$options.length || (event.key !== 'ArrowDown' && event.key !== 'ArrowUp')) {
                return;
            }

            event.preventDefault();
            if (event.key === 'ArrowDown') {
                activeIndex = Math.min(activeIndex + 1, $options.length - 1);
            } else {
                activeIndex = activeIndex < 0 ? $options.length - 1 : Math.max(activeIndex - 1, 0);
            }

            var $active = $options.eq(activeIndex);
            $options.attr('aria-selected', 'false');
            $active.attr('aria-selected', 'true');
            $search.attr('aria-activedescendant', $active.attr('id'));
            $active[0].scrollIntoView({block: 'nearest'});
        });

        $results.on('mousedown', '[role="option"]', function (event) {
            event.preventDefault();
        }).on('click', '[role="option"]', function () {
            chooseUser($(this));
        });

        updateUsers();

        return {
            close: closeResults,
            validate: function () {
                if (chosen.size) {
                    return true;
                }
                $search.trigger('focus');
                $feedback.text(config.selectUser);
                return false;
            }
        };
    }

    function updateAudience() {
        $rows.each(function () {
            var $row = $(this);
            var visible = $row.data('notification-audience') === $audience.val();
            $row.prop('hidden', !visible).find(':input').prop('disabled', !visible);
        });
    }

    var recipientPicker = bindUserPicker($form.find('[data-notification-user-picker]'));
    var $groupForm = $('#directorist-notification-group-form');
    var memberPicker = bindUserPicker($groupForm.find('[data-notification-user-picker]'));
    if ($groupForm.find('[name="group_id"]').val() !== '0' && $groupForm.is(':visible')) {
        $groupForm.find('[name="group_name"]').trigger('focus');
    }

    $groupForm.on('submit', function (event) {
        if (!memberPicker.validate()) {
            event.preventDefault();
            return;
        }
        $groupForm.find('[type="submit"]').prop('disabled', true);
    });

    $audience.on('change', function () {
        recipientPicker.close();
        updateAudience();
    });
    $form.find('[name="roles[]"]').on('change', function () {
        $('#directorist-notification-role-feedback').empty();
    });
    updateAudience();

    $('[data-delete-notification-group]').on('submit', function (event) {
        if (!window.confirm(config.deleteGroup)) {
            event.preventDefault();
        }
    });

    var $feedback = $form.find('[data-notification-feedback]');
    var $preview = $form.find('[data-notification-preview]');
    var $previewButton = $form.find('[data-preview-notification]');
    var $sendButton = $form.find('[type="submit"]');
    var busy = false;
    var sending = false;

    function audienceIsReady() {
        if (!$form[0].reportValidity()) {
            return false;
        }
        if ($audience.val() === 'selected') {
            return recipientPicker.validate();
        }
        if ($audience.val() === 'groups' && !$form.find('[name="roles[]"]:checked').length) {
            $('#directorist-notification-role-feedback').text(config.selectRole);
            $form.find('[name="roles[]"]').first().trigger('focus');
            return false;
        }
        return true;
    }

    function setBusy(value) {
        busy = value;
        $sendButton.add($previewButton).prop('disabled', busy || sending);
    }

    function requestError(request) {
        var response = request && request.responseJSON;
        $feedback.text(response && typeof response.data === 'string' ? response.data : config.requestError);
    }

    function previewFields() {
        return $form.serializeArray().filter(function (field) {
            return ['action', 'previous_id', '_wp_http_referer'].indexOf(field.name) === -1;
        });
    }

    function checkAudience(confirmSend) {
        if (busy || !audienceIsReady()) {
            return;
        }
        var fields = previewFields();
        var snapshot = $.param(fields);

        setBusy(true);
        $feedback.empty();
        $preview.prop('hidden', true);
        fields.push({name: 'action', value: config.previewAction});

        $.post(config.ajaxUrl, fields).done(function (response) {
            if (!response.success) {
                requestError();
                return;
            }
            if ($.param(previewFields()) !== snapshot) {
                return;
            }

            var preview = response.data;
            $preview.find('[data-preview-title]').text(preview.title);
            $preview.find('[data-preview-body]').text(preview.body);
            $preview.find('[data-preview-audience]').text(preview.summary);
            $preview.prop('hidden', false);
            $feedback.text(preview.summary);

            if (confirmSend && window.confirm(preview.confirm)) {
                sending = true;
                $form[0].submit();
            }
        }).fail(requestError).always(function () {
            setBusy(false);
        });
    }

    $form.on('input change', function () {
        $feedback.empty();
        $preview.prop('hidden', true);
    }).on('submit', function (event) {
        event.preventDefault();
        checkAudience(true);
    });

    $previewButton.on('click', function () {
        checkAudience(false);
    });
});
