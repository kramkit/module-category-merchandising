define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var states = {
        queued: $t('Queued'), restoring: $t('Restoring'), refreshing: $t('Refreshing'),
        attention: $t('Needs attention'), blocked: $t('Blocked'), failed: $t('Failed'),
        waiting: $t('Waiting'), review: $t('Needs review'), superseded: $t('Superseded')
    };

    function format(phrase, values) {
        return phrase.replace(/%([1-9])/g, function (token, index) {
            return index <= values.length ? String(values[index - 1]) : token;
        });
    }

    function age(seconds) {
        var minutes = Math.floor(Math.max(0, Number(seconds) || 0) / 60);

        if (!minutes) {
            return $t('less than a minute');
        }
        if (minutes < 60) {
            return format($t('%1 min'), [minutes]);
        }
        if (minutes < 1440) {
            return format($t('%1 h'), [Math.floor(minutes / 60)]);
        }
        return format($t('%1 d'), [Math.floor(minutes / 1440)]);
    }

    return function (config, element) {
        var root = $(element), workspace = root.closest('.kk-merch'),
            store = workspace.find('[data-role="store"]'), fields = Object.create(null),
            selected = '', pending, loaded = false, next = 0;

        root.find('[data-ko]').each(function () {
            fields[this.getAttribute('data-ko')] = $(this);
        });

        function syncControls() {
            fields.kind.prop('disabled', !selected || !!pending);
            fields.refresh.prop('disabled', !selected || !!pending);
            fields.more.prop('hidden', !next).prop('disabled', !!pending);
            fields.items.attr('aria-busy', String(!!pending));
        }

        function syncStore() {
            var current = String(store.val() || '');

            current = /^[1-9][0-9]*$/.test(current) ? current : '';
            if (current === selected) {
                return;
            }
            selected = current;
            if (pending) {
                var previous = pending;

                pending = null;
                previous.abort();
            }
            loaded = false;
            next = 0;
            fields.items.empty();
            fields.counts.empty();
            fields.status.empty();
            fields.error.empty().prop('hidden', true);
            fields.scope.text(selected ? format($t('Store view · %1'), [store.find('option:selected').text().trim()]) :
                $t('Select an active store view above.'));
            syncControls();
        }

        function item(row, kind, storeId) {
            var entry = $('<li class="ko-item">'), heading = $('<div class="ko-heading">').appendTo(entry),
                url = new URL(root.attr('data-board-url'), window.location.href);

            $('<span class="ko-state">').attr('data-state', row.state)
                .text(states[row.state] || $t('Unknown')).appendTo(heading);
            $('<strong>').text(kind === 'jobs' ? format($t('Job #%1'), [row.id]) :
                format($t('Audit #%1 · Job #%2'), [row.id, row.jobId])).appendTo(heading);
            url.searchParams.set('merch_category', row.category);
            url.searchParams.set('merch_store', storeId);
            $('<a class="ko-category" target="_blank" rel="noopener noreferrer">')
                .attr('href', url.href)
                .attr('aria-label', format($t('Open category #%1 in a new tab'), [row.category]))
                .text(format($t('Category #%1 ↗'), [row.category])).appendTo(heading);
            $('<p class="ko-meta">').text(kind === 'jobs' ?
                format($t('%1 of %2 refresh steps · %3 assignments · Age %4 · Last progress %5 ago'),
                    [row.progress, row.refreshTotal, row.total, age(row.age), age(row.idle)]) :
                format($t('%1 of %2 assignments checked · Age %3'), [row.checked, row.total, age(row.age)]))
                .appendTo(entry);
            $('<p>').text(row.guidance).appendTo(entry);
            return entry;
        }

        function load(before) {
            var scope, kind, request;

            syncStore();
            if (!selected || pending || !element.open) {
                return;
            }
            scope = selected;
            kind = fields.kind.val();
            fields.error.empty().prop('hidden', true);
            fields.status.text($t('Loading operations queue…'));
            request = $.ajax({
                url: root.attr('data-url'), type: 'POST', dataType: 'json',
                data: {form_key: window.FORM_KEY, store: scope, kind: kind, before: before}
            });
            pending = request;
            syncControls();
            request.done(function (result) {
                if (pending !== request || selected !== scope) {
                    return;
                }
                if (!result || result.kind !== kind || String(result.store) !== scope ||
                    !Array.isArray(result.items) || !result.counts) {
                    fields.status.empty();
                    fields.error.text($t('The queue response was incomplete. Refresh the page and try again.'))
                        .prop('hidden', false);
                    return;
                }
                if (!before) {
                    fields.items.empty();
                }
                result.items.forEach(function (row) {
                    fields.items.append(item(row, kind, scope));
                });
                loaded = true;
                next = result.next || 0;
                fields.counts.text(format($t('%1 open jobs · %2 unresolved checks · Checked %3 UTC'),
                    [result.counts.jobs, result.counts.audits, result.checkedAt]));
                fields.status.text(fields.items.children().length ?
                    format($t('Showing %1 items, newest first.'), [fields.items.children().length]) :
                    $t('No items need attention in this queue.'));
                if (before && !next && document.activeElement === fields.more[0]) {
                    fields.status.trigger('focus');
                }
            }).fail(function (xhr, status) {
                if (pending !== request || status === 'abort' || selected !== scope) {
                    return;
                }
                fields.status.empty();
                fields.error.text(xhr.responseJSON && xhr.responseJSON.message ||
                    $t('The operations queue is unavailable. Refresh the page if your Admin session has expired.'))
                    .prop('hidden', false);
            }).always(function () {
                if (pending === request) {
                    pending = null;
                    syncControls();
                }
            });
        }

        store.on('change input', function () {
            syncStore();
            if (element.open) {
                load(0);
            }
        });
        root.on('toggle', function (event) {
            if (event.target === element && element.open && !loaded) {
                load(0);
            }
        });
        fields.kind.on('change', function () {
            fields.items.empty();
            next = 0;
            loaded = false;
            load(0);
        });
        fields.refresh.on('click', function () { load(0); });
        fields.more.on('click', function () { if (next) { load(next); } });
        syncStore();
        syncControls();
    };
});
