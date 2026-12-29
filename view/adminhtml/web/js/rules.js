define([
    'jquery',
    'mage/translate',
    'Magento_Ui/js/modal/confirm'
], function ($, $t, confirm) {
    'use strict';

    var fields = {
            sku: [$t('SKU'), ['eq', 'contains', 'prefix']],
            name: [$t('Product name'), ['eq', 'contains', 'prefix']],
            type: [$t('Product type'), ['eq']],
            manufacturer: [$t('Manufacturer'), ['eq']],
            color: [$t('Color'), ['eq']],
            size: [$t('Size'), ['eq']],
            price: [$t('Price'), ['gte', 'lte']],
            created_at: [$t('Creation date (UTC)'), ['gte', 'lte']],
            available: [$t('Available on website'), ['eq']]
        },
        operators = {
            eq: $t('Equals'),
            contains: $t('Contains'),
            prefix: $t('Starts with'),
            gte: $t('At least'),
            lte: $t('At most')
        },
        actions = {
            added: $t('Added'),
            removed: $t('Removed'),
            held: $t('Held'),
            moved: $t('Moved'),
            skipped: $t('Skipped')
        },
        lists = ['keep', 'exclude', 'boost', 'demote'];

    function select() {
        return $('<select class="admin__control-select">');
    }

    function option(control, value, label) {
        $('<option>').val(value).text(label).appendTo(control);
    }

    function labeled(control, label) {
        return $('<label>').text(label).append(control);
    }

    return function (config, element) {
        var root = $(element),
            board = root.closest('.kk-merch'),
            store = board.find('[data-role="store"]'),
            category = board.find('[data-role="category"]'),
            pageSize = 50, offset = 0,
            active, loaded, pending, busy = false, reload = false;

        function field(name) {
            return root.find('[data-kr="' + name + '"]');
        }

        function message(role, value) {
            field(role).text(value).prop('hidden', !value);
        }

        function currentScope() {
            return active && !active.restore && active.category === Number(category.val()) &&
                active.store === Number(store.val());
        }

        function editing() {
            return currentScope() && loaded && (!loaded.version || loaded.storeId === active.store);
        }

        function ready() {
            return pending && editing() && !busy && pending.result.changed && !pending.result.blocked.length &&
                (!pending.result.warnings.length || field('acknowledge').is(':checked'));
        }

        function refreshControls() {
            field('editor-fields').prop('disabled', busy || !editing());
            field('pause').prop('disabled', busy || !editing());
            field('preview-restore').prop('disabled', busy || !editing());
            field('retry').prop('disabled', busy);
            field('apply').prop('disabled', !ready());
        }

        function discardPreview() {
            pending = null;
            field('review').prop('hidden', true);
            field('acknowledge').prop('checked', false);
            refreshControls();
        }

        function request(action, done, extra) {
            if (busy || !currentScope() || board.attr('aria-busy') === 'true') {
                return;
            }
            busy = true;
            root.attr('aria-busy', 'true');
            board.trigger('merch:busy', [true]);
            refreshControls();
            message('error', '');
            if (action !== 'load') {
                message('notice', '');
            }

            $.ajax({
                url: root.attr('data-url'),
                type: 'POST',
                dataType: 'json',
                showLoader: true,
                data: $.extend({
                    form_key: window.FORM_KEY,
                    category: active.category,
                    store: active.store,
                    action: action,
                    version: loaded ? loaded.version : 0
                }, extra)
            }).always(function () {
                busy = false;
                root.removeAttr('aria-busy');
                board.trigger('merch:busy', [false]);
                refreshControls();
            }).done(function (result) {
                if (result) {
                    done(result);
                } else {
                    message('error', $t('Refresh the page and sign in again.'));
                }
            }).fail(function (xhr) {
                message('error', xhr.responseJSON && xhr.responseJSON.message ||
                    $t('Check your connection and permissions, then try again.'));
                field('retry').prop('hidden', action !== 'load');
                if (action === 'apply' || action === 'restore') {
                    discardPreview();
                }
            });
        }

        function renumber(container, add, label, limit, minimum) {
            var rows = field(container).children();

            rows.each(function (index) {
                $(this).children('legend').text(label.replace('%1', index + 1));
                $(this).children('button').prop('disabled', rows.length <= minimum);
            });
            field(add).prop('disabled', rows.length >= limit);
        }

        function labelConditions() {
            renumber('conditions', 'add-condition', $t('Condition %1'), 12, 1);
        }

        function labelLocks() {
            renumber('locks', 'add-lock', $t('Slot lock %1'), 500, 0);
        }

        function appendCondition(saved, focus) {
            var condition = saved || {field: 'sku', operator: 'eq', value: ''},
                row = $('<fieldset class="kr-row">').append('<legend>'),
                attribute = select(), comparison = select(),
                valueLabel = $('<label>'),
                remove = $('<button type="button">').text($t('Remove'));

            function setValue(name, value) {
                var choices = loaded.attributes[name], control;

                if (choices || ['manufacturer', 'color', 'size', 'available'].includes(name)) {
                    control = select();
                    option(control, '', $t('Choose a value'));
                    if (name === 'available') {
                        choices = [{value: '1', label: $t('Yes')}, {value: '0', label: $t('No')}];
                    }
                    (choices || []).forEach(function (choice) {
                        option(control, choice.value, choice.label);
                    });
                    if (value && !control.find('option').toArray().some(function (entry) {
                        return entry.value === value;
                    })) {
                        option(control, value, $t('Saved value %1').replace('%1', value));
                    }
                } else {
                    control = $('<input class="admin__control-text">').attr('type',
                        name === 'created_at' ? 'date' : 'text');
                    if (name === 'price') {
                        control.attr({inputmode: 'decimal', pattern: '[0-9]+([.][0-9]{1,4})?'});
                    }
                    if (name === 'type') {
                        control.attr('placeholder', $t('e.g. simple or configurable'));
                    }
                }
                valueLabel.text($t('Value')).append(control.attr('data-kr-value', '').val(value)
                    .prop('required', true));
            }

            function setOperators(value) {
                comparison.empty();
                fields[attribute.val()][1].forEach(function (operator) {
                    option(comparison, operator, operators[operator]);
                });
                comparison.val(value || 'eq');
                if (!comparison.val()) {
                    comparison.prop('selectedIndex', 0);
                }
            }

            Object.keys(fields).forEach(function (name) {
                option(attribute, name, fields[name][0]);
            });
            attribute.attr('data-kr-field', '').val(condition.field).on('change', function () {
                setOperators('');
                setValue(attribute.val(), '');
            });
            comparison.attr('data-kr-operator', '');
            setOperators(condition.operator);
            setValue(condition.field, String(condition.value));
            row.append(labeled(attribute, $t('Product field')), labeled(comparison, $t('Operator')),
                valueLabel, remove).appendTo(field('conditions'));
            remove.on('click', function () {
                var next = row.next().add(row.prev()).first();

                row.remove();
                labelConditions();
                next.find('[data-kr-field]').trigger('focus');
                discardPreview();
            });
            labelConditions();
            if (focus) {
                attribute.trigger('focus');
            }
        }

        function appendLock(saved, focus) {
            var row = $('<fieldset class="kr-row kr-lock">').append('<legend>'),
                sku = $('<input type="text" class="admin__control-text" required data-kr-sku>'),
                slot = $('<input type="number" class="admin__control-text" required data-kr-slot>')
                    .attr({min: 1, max: 500, step: 1}),
                remove = $('<button type="button">').text($t('Remove'));

            sku.val(saved ? saved.sku : '');
            slot.val(saved ? saved.slot : '');
            row.append(labeled(sku, $t('SKU')), labeled(slot, $t('Slot')), remove).appendTo(field('locks'));
            remove.on('click', function () {
                row.remove();
                labelLocks();
                field('add-lock').trigger('focus');
                discardPreview();
            });
            labelLocks();
            if (focus) {
                sku.trigger('focus');
            }
        }

        function setSourceMode() {
            var manual = field('source').val() === 'manual';

            field('manual-label').prop('hidden', !manual);
            field('source-id').prop('required', manual).prop('disabled', !manual);
        }

        function configure(result) {
            var rule = result.rule || {}, source = field('source').empty(),
                savedSource = String(rule.source || '');

            loaded = result;
            loaded.attributes = loaded.attributes || {};
            option(source, '', $t('Choose a category'));
            (loaded.sourceOptions || []).filter(function (entry) {
                return Number(entry.id) !== active.category;
            }).forEach(function (entry) {
                option(source, entry.id, entry.name + ' (#' + entry.id + ')');
            });
            option(source, 'manual', $t('Enter a category ID'));
            source.val(savedSource);
            if (!source.val() && savedSource) {
                source.val('manual');
            }
            field('source-id').val(savedSource);
            setSourceMode();
            field('name').val(rule.name || '');
            field('mode').val(rule.mode || 'all');
            field('minimum').val(rule.minimum || 0);
            field('conditions').empty();
            (rule.conditions || [null]).forEach(function (condition) {
                appendCondition(condition, false);
            });
            field('locks').empty();
            (rule.locks || []).forEach(function (lock) {
                appendLock(lock, false);
            });
            labelLocks();
            lists.forEach(function (name) {
                field(name).val((rule[name] || []).join('\n'));
            });
            field('automatic').prop('checked', !!rule.automatic);
            message('last-run', loaded.lastRun ? $t('Last scheduled change at %1').replace('%1', loaded.lastRun) : '');
            field('rule-status').text(rule.name ?
                $t('%1 · %2').replace('%2', rule.automatic ? $t('Scheduled') : $t('Manual')).replace('%1', function () {
                    return rule.name;
                }) :
                $t('No rule saved'));
            field('editor').prop('hidden', false);
            field('retry').prop('hidden', true);
            field('pause').prop('hidden', !rule.automatic || !editing());
            field('preview-restore').prop('hidden', !loaded.canRestore || !editing());
            if (!editing()) {
                message('notice', $t('This rule uses store view ID %1. Switch to that store view to edit or preview it.')
                    .replace('%1', loaded.storeId));
            }
            refreshControls();
        }

        function load() {
            request('load', configure);
        }

        function getRule() {
            var source = field('source').val(),
                rule = {
                    name: field('name').val().trim(),
                    source: Number(source === 'manual' ? field('source-id').val() : source),
                    mode: field('mode').val(),
                    conditions: field('conditions').children().map(function () {
                        var row = $(this);

                        return {
                            field: row.find('[data-kr-field]').val(),
                            operator: row.find('[data-kr-operator]').val(),
                            value: row.find('[data-kr-value]').val().trim()
                        };
                    }).get(),
                    minimum: Number(field('minimum').val()),
                    locks: field('locks').children().map(function () {
                        return {
                            sku: $(this).find('[data-kr-sku]').val().trim(),
                            slot: Number($(this).find('[data-kr-slot]').val())
                        };
                    }).get(),
                    automatic: field('automatic').is(':checked')
                };

            lists.forEach(function (name) {
                rule[name] = field(name).val().split(/\r?\n/).map(function (sku) {
                    return sku.trim();
                }).filter(Boolean);
            });
            return rule;
        }

        function renderRows(start) {
            var rows = field('comparison').empty(),
                fragment = document.createDocumentFragment(),
                term = field('find').val().trim().toLocaleLowerCase(),
                action = field('action-filter').val(),
                matches = pending.result.rows.filter(function (item) {
                    return (!action || item.action === action) && (!term ||
                        [item.sku, item.name, item.reason].join(' ').toLocaleLowerCase().includes(term));
                }),
                end;

            offset = Math.max(0, start || 0);
            end = Math.min(offset + pageSize, matches.length);
            field('range').text(end ? $t('%1–%2 of %3').replace('%1', offset + 1)
                .replace('%2', end).replace('%3', matches.length) : '');
            field('prev').prop('disabled', offset === 0).prop('hidden', matches.length <= pageSize);
            field('next').prop('disabled', end === matches.length).prop('hidden', matches.length <= pageSize);
            matches.slice(offset, end).forEach(function (item) {
                var row = $('<tr>').attr('data-change', item.action).appendTo(fragment),
                    product = $('<th scope="row">').appendTo(row);
                $('<strong>').text(item.sku).appendTo(product);
                $('<div class="kr-help">').text(item.name).appendTo(product);
                [actions[item.action], item.from, item.to, item.source, item.reason,
                    item.coverage === null ? null : $t('%1%').replace('%1', item.coverage)].forEach(function (data) {
                    $('<td>').text(data === null ? '—' : data).appendTo(row);
                });
            });
            rows.append(fragment).closest('.kr-table').scrollTop(0);
            field('empty').prop('hidden', matches.length > 0);
        }

        function showList(name, entries) {
            var list = field(name).empty().prop('hidden', !entries.length);

            entries.forEach(function (entry) {
                $('<li>').text(entry).appendTo(list);
            });
        }

        function showPreview(result, restore, rule) {
            pending = {result: result, restore: restore, rule: rule};
            field('review-title').text(restore ? $t('Previous assignments comparison') : $t('Rule comparison'));
            message('review-status', result.blocked.length ? $t('Resolve the issues below before publishing.') :
                (result.changed ? $t('Review the proposed changes before publishing.') :
                    $t('This preview has no changes to publish.')));
            message('views', result.views.length ?
                $t('Applies across %1').replace('%1', function () {
                    return result.views.join(', ');
                }) : '');
            ['added', 'removed', 'held', 'moved'].forEach(function (name) {
                field(name).text(result.counts[name]);
            });
            showList('blocked', result.blocked);
            showList('warnings', result.warnings);
            field('acknowledgement').prop('hidden', !result.warnings.length || !!result.blocked.length ||
                !result.changed);
            field('apply').text(restore ? $t('Restore assignments') : $t('Publish rule'));
            field('find').val('');
            field('action-filter').val('');
            renderRows();
            refreshControls();
            field('review').prop('hidden', false).trigger('focus');
        }

        function preview(restore) {
            var rule;

            if (!editing() || busy || board.attr('aria-busy') === 'true') {
                return;
            }
            discardPreview();
            if (!restore) {
                rule = getRule();
                if (!rule.name || Array.from(rule.name).length > 100 || !Number.isSafeInteger(rule.source) ||
                    rule.source < 2 || rule.source > 4294967295 ||
                    rule.source === active.category || rule.conditions.some(function (condition) {
                        return !condition.value || Array.from(condition.value).length > 255;
                    }) || rule.locks.some(function (lock) {
                        return !lock.sku;
                    })) {
                    message('error', $t('Check the rule name (100 characters), source, conditions (255 characters) and slot locks.'));
                    return;
                }
                rule = JSON.stringify(rule);
            }
            request(restore ? 'previewRestore' : 'preview', function (result) {
                showPreview(result, restore, rule);
            }, restore ? {} : {rule: rule});
        }

        function written(result) {
            discardPreview();
            message('notice', result.message);
            reload = true;
            board.trigger('merch:changed');
        }

        function publish() {
            var review = pending, counts;

            if (!ready()) {
                return;
            }
            counts = review.result.counts;
            confirm({
                title: review.restore ? $t('Restore these assignments?') : $t('Publish this rule?'),
                content: $t('Across all store views, this adds %1 products, removes %2 and moves %3.')
                    .replace('%1', Number(counts.added)).replace('%2', Number(counts.removed))
                    .replace('%3', Number(counts.moved)),
                actions: {
                    confirm: function () {
                        if (pending === review && ready()) {
                            request(review.restore ? 'restore' : 'apply', written, {
                                version: review.result.version,
                                revision: review.result.revision,
                                rule: review.rule,
                                reviewed: '1'
                            });
                        }
                    }
                }
            });
        }

        function pause() {
            var saved = loaded;

            if (busy || !editing() || !saved.rule || !saved.rule.automatic) {
                return;
            }
            confirm({
                title: $t('Pause automatic application?'),
                content: $t('This category rule will stop running on schedule.'),
                actions: {
                    confirm: function () {
                        if (saved === loaded && editing()) {
                            request('pause', written, {reviewed: '1'});
                        }
                    }
                }
            });
        }

        board.on('merch:loaded', function (event, data) {
            var next = {
                    category: Number(data.categoryId || category.val()),
                    store: Number(data.storeId),
                    restore: !!data.restore,
                    lastId: data.lastId
                },
                switched = !active || next.store !== active.store || next.category !== active.category;

            if (switched || next.restore || active.lastId !== next.lastId) {
                discardPreview();
            }
            active = next;
            root.prop('hidden', next.restore);
            if (switched || reload) {
                loaded = null;
                field('editor').prop('hidden', true);
                field('pause').prop('hidden', true);
                field('preview-restore').prop('hidden', true);
                field('retry').prop('hidden', true);
                field('rule-status').text('');
                message('error', '');
                if (switched) {
                    message('notice', '');
                }
                reload = false;
            }
            refreshControls();
            if (root.prop('open') && !loaded && currentScope()) {
                load();
            }
        });

        store.add(category).on('input change', discardPreview);
        root.on('toggle', function () {
            if (root.prop('open') && !loaded) {
                load();
            }
        });
        field('retry').on('click', load);
        field('editor').on('input change', discardPreview).on('submit', function (event) {
            event.preventDefault();
            preview(false);
        });
        field('source').on('change', setSourceMode);
        field('add-condition').on('click', function () {
            appendCondition(null, true);
            discardPreview();
        });
        field('add-lock').on('click', function () {
            appendLock(null, true);
            discardPreview();
        });
        field('preview-restore').on('click', function () {
            preview(true);
        });
        field('find').on('input', function () {
            renderRows(0);
        });
        field('action-filter').on('change', function () {
            renderRows(0);
        });
        field('prev').on('click', function () {
            renderRows(offset - pageSize);
        });
        field('next').on('click', function () {
            renderRows(offset + pageSize);
        });
        field('acknowledge').on('change', refreshControls);
        field('apply').on('click', publish);
        field('pause').on('click', pause);
    };
});
