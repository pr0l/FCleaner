$(function () {
    $('#fcleaner-filter-fields').on('input change', ':input[name], #cleanup-customers', function () {
        $('[data-fcleaner-reviewed]').prop('disabled', true);
        $('#fcleaner-review-stale').removeClass('hidden');
    });

    if (!$.fn.select2) {
        return;
    }

    var $form = $('#fcleaner-filters');
    var $mailboxes = $('#cleanup-mailboxes');
    var $folders = $('#cleanup-folders');
    var $agent = $('#cleanup-agent');
    var $customerIds = $('#cleanup-customer-ids');
    var $customers = $('#cleanup-customers');
    var language = {
        noResults: function () { return 'Ничего не найдено'; },
        inputTooShort: function () { return 'Введите хотя бы 2 символа'; },
        searching: function () { return 'Поиск…'; },
        loadingMore: function () { return 'Загрузка…'; },
        errorLoading: function () { return 'Не удалось загрузить результаты'; },
        removeItem: function () { return 'Убрать из выбора'; }
    };

    function selectOptions(placeholder) {
        return { width: '100%', placeholder: placeholder, closeOnSelect: false, language: language };
    }

    if ($folders.length) {
        var defaultsMatcher = $.fn.select2.defaults.defaults.matcher;
        var folderOptions = selectOptions('Выберите папки');

        function inSelectedMailbox(option) {
            var ids = $mailboxes.val() || [];
            var mailbox = option.getAttribute('data-mailbox');
            return !ids.length || !mailbox || ids.indexOf(mailbox) !== -1;
        }

        folderOptions.matcher = function (params, item) {
            if (item.children) {
                var options = item.children.filter(function (child) {
                    return inSelectedMailbox(child.element);
                });
                if (!options.length) {
                    return null;
                }
                item = $.extend({}, item, { children: options });
            }
            return defaultsMatcher(params, item);
        };
        folderOptions.templateSelection = function (item) {
            var group = item.element && item.element.parentNode;
            return group && group.tagName === 'OPTGROUP' ? group.label + ' / ' + item.text : item.text;
        };

        function updateFolders() {
            var $selected = $folders.find(':selected');
            var conflict = $selected.toArray().some(function (option) {
                return !inSelectedMailbox(option);
            });
            var needsAgent = $selected.is('[data-needs-agent]');
            var showAgent = needsAgent || ($selected.length > 0 && Boolean($agent.val()));
            $('#cleanup-folder-conflict').toggleClass('hidden', !conflict);
            $('#cleanup-agent-field').toggleClass('hidden', !showAgent);
            $('label[for="cleanup-agent"]').text(needsAgent ? 'Агент для папки «Только свои»' : 'Агент для выбранных папок');
            $('#cleanup-agent-help').toggleClass('hidden', !needsAgent);
            $('#cleanup-agent-saved-help').toggleClass('hidden', needsAgent);
            $agent.prop('disabled', !showAgent).prop('required', needsAgent)
                .attr('aria-describedby', needsAgent ? 'cleanup-agent-help' : 'cleanup-agent-saved-help');
        }

        $mailboxes.select2(selectOptions('Выберите ящики')).on('change', updateFolders);
        $folders.select2(folderOptions).on('change', updateFolders);
        $agent.on('change', updateFolders);
        updateFolders();
    }

    if ($customers.length && typeof initCustomerSelector === 'function') {
        var customerOptions = selectOptions($customers.attr('placeholder'));
        customerOptions.allow_non_emails = true;
        customerOptions.templateResult = customerOptions.templateSelection = function (item) {
            return item.text || 'Клиент №' + item.id;
        };
        $('#cleanup-customer-picker').removeClass('hidden');
        initCustomerSelector($customers, customerOptions);
        $customerIds.prop('type', 'hidden');
        $('#cleanup-customer-label').attr('for', 'cleanup-customers').text('Клиенты');
        $customers.on('change', function () {
            var ids = ($customers.val() || []).join(',');
            $customerIds.val(ids);
            $('#cleanup-customer-limit').toggleClass('hidden', ids.length <= 2000);
        });
        $form.on('submit', function (event) {
            var submitter = event.originalEvent && event.originalEvent.submitter;
            if ((!submitter || !submitter.formNoValidate) && $customerIds.val().length > 2000) {
                event.preventDefault();
                $customers.select2('open');
            }
        });
    }
});
