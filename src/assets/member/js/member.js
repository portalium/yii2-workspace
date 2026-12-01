(function ($) {
    'use strict';

    var $modulesModal = $('#member-modules-modal');
    if ($modulesModal.length) {
        var $modulesForm = $('#member-modules-form');
        var $modulesError = $('#member-modules-error');
        var adminRoles = $modulesForm.data('admin') || {};
        var current = {given: {}, owner: false, hasRoles: 0};
        var clearing = false;

        $(document).on('click', '.member-modules', function () {
            var $button = $(this);
            var hand = $button.data('hand') || {};
            current.given = $button.data('given') || {};
            current.owner = String($button.data('owner')) === '1';
            current.hasRoles = parseInt($button.data('has-roles'), 10) || 0;
            clearing = false;
            $('#member-modules-id-user').val(String($button.data('user')));
            $('#member-modules-title').text($button.attr('title') + ': ' + String($button.data('username')));
            $('#member-modules-clear').toggleClass('d-none', current.hasRoles === 0);
            $modulesError.addClass('d-none').text('');
            $('.member-module-roles').each(function () {
                var $group = $(this);
                var module = $group.data('module');
                var value = hand[module] || '';
                var locked = current.owner && value !== '' && adminRoles[module] === value;
                $group.data('initial', value);
                $group.attr('title', locked ? $modulesModal.data('owner-keeps') : null);
                $group.find('input[type=radio]').each(function () {
                    this.checked = this.value === value;
                    this.disabled = locked && this.value !== value;
                });
            });
            $('.member-module-given').each(function () {
                var roles = current.given[$(this).data('module')] || [];
                $(this).text(roles.length ? roles.join(', ') : '—');
            });
            bootstrap.Modal.getOrCreateInstance($modulesModal[0]).show();
        });

        $('#member-modules-clear').on('click', function () {
            if (!window.confirm($(this).data('ask'))) {
                return false;
            }
            clearing = true;
        });

        // Only modules whose choice changed are sent; the others keep every role they hold now.
        $modulesForm.on('submit', function (event) {
            if (clearing) {
                clearing = false;
                return;
            }
            var anyRole = current.hasRoles > 0 || Object.keys(current.given).length > 0;
            $('.member-module-roles').each(function () {
                if (($(this).find('input[type=radio]:checked').val() || '') !== '') {
                    anyRole = true;
                }
            });
            if (!anyRole) {
                event.preventDefault();
                $modulesError.text($modulesError.data('empty')).removeClass('d-none');
                return;
            }
            $('.member-module-roles').each(function () {
                var $group = $(this);
                var checked = $group.find('input[type=radio]:checked').val() || '';
                if (checked === String($group.data('initial'))) {
                    $group.find('input[type=radio]').prop('disabled', true);
                }
            });
        });
    }

    var $bulkModal = $('#member-bulk-modal');
    if ($bulkModal.length) {
        var $bulkError = $('#member-bulk-error');
        var $bulkTitle = $('#member-bulk-title');
        $('#member-bulk').on('click', function () {
            var ids = $('#member-grid').yiiGridView('getSelectedRows');
            var $holder = $('#member-bulk-ids').empty();
            $.each(ids, function (index, id) {
                $holder.append($('<input type="hidden" name="ids[]">').val(id));
            });
            $bulkError.addClass('d-none').text('');
            if (!ids.length) {
                $bulkError.text($bulkError.data('no-member')).removeClass('d-none');
            }
            $bulkTitle.text(ids.length ? String($bulkTitle.data('count')).replace('__N__', ids.length) : $bulkTitle.text());
            bootstrap.Modal.getOrCreateInstance($bulkModal[0]).show();
        });
        $('#member-bulk-form').on('submit', function (event) {
            var message = '';
            if (!$('#member-bulk-ids input').length) {
                message = $bulkError.data('no-member');
            } else if (!$('.member-bulk-role:checked').length) {
                message = $bulkError.data('no-role');
            }
            if (message) {
                event.preventDefault();
                $bulkError.text(message).removeClass('d-none');
            }
        });
    }

    var $modal = $('#member-modal');
    if (!$modal.length) {
        return;
    }
    var $title = $('#member-modal-title');
    var $hidden = $('#member-id-user');
    var $select = $('#member-user');
    var $userField = $('#member-user-field');
    var $userName = $('#member-user-name');
    var $mode = $('#member-mode');
    var $error = $('#member-error');

    function open(userId, username, roleIds) {
        var editing = userId !== null;
        $title.text(editing ? $title.data('edit') : $title.data('add'));
        $mode.val(editing ? 'edit' : 'add');
        $error.addClass('d-none').text('');
        $userField.toggleClass('d-none', editing);
        $select.val(null).trigger('change');
        // Set after the select is reset: its change handler would otherwise clear the edited member's id.
        $hidden.val(editing ? userId : '');
        $userName.toggleClass('d-none', !editing).text(editing ? username : '');
        $('.member-role').each(function () {
            this.checked = roleIds.indexOf(parseInt(this.value, 10)) !== -1;
        });
        bootstrap.Modal.getOrCreateInstance($modal[0]).show();
    }

    $select.on('change', function () {
        if (!$userField.hasClass('d-none')) {
            $hidden.val($select.val() || '');
        }
    });

    $('#member-form').on('submit', function (event) {
        var message = '';
        if (!$hidden.val()) {
            message = $error.data('no-user');
        } else if ($mode.val() === 'add' && !$('.member-role:checked').length) {
            message = $error.data('no-role');
        }
        if (message) {
            event.preventDefault();
            $error.text(message).removeClass('d-none');
        }
    });

    $('#member-add').on('click', function () {
        open(null, '', []);
    });

    $(document).on('click', '.member-edit', function () {
        var $button = $(this);
        open(String($button.data('user')), String($button.data('username')), $button.data('roles') || []);
    });
})(jQuery);
