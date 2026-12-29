define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var states = {
            queued: $t('Queued'),
            waiting: $t('Waiting'),
            passed: $t('Passed'),
            review: $t('Needs review'),
            failed: $t('Failed'),
            superseded: $t('Superseded')
        },
        operations = {
            apply: $t('Apply'),
            restore: $t('Restore'),
            recheck: $t('Recheck')
        };

    function format(phrase, values) {
        return phrase.replace(/%([1-9])/g, function (token, index) {
            return index <= values.length ? String(values[index - 1]) : token;
        });
    }

    function label(labels, key) {
        return Object.prototype.hasOwnProperty.call(labels, key) ? labels[key] : $t('Unknown');
    }

    function timestamp(created) {
        var utc = String(created).replace(/(?:Z|\+00:00| UTC)$/i, '');

        return $('<time>').attr('datetime', utc.replace(' ', 'T') + 'Z')
            .text(format($t('%1 UTC'), [utc.replace('T', ' ')]));
    }

    function viewsDetail(views) {
        var details = $('<details class="ka-views">'),
            list = $('<ul class="ka-view-list" role="list">');

        $('<summary>').text($t('Store-view details')).appendTo(details);
        views.forEach(function (view) {
            var item = $('<li>').appendTo(list);

            $('<strong>').text(view.store).appendTo(item);
            $('<span class="ka-counts">').text(format($t('%1 indexed · %2 observed in guest sample'),
                [view.indexed, view.observed])).appendTo(item);
            if (view.detail) {
                $('<p>').text(view.detail).appendTo(item);
            }
        });

        return details.append(list);
    }

    return function (config, element) {
        var root = $(element),
            workspace = root.closest('.kk-merch'),
            category = workspace.find('[data-role="category"]'),
            store = workspace.find('[data-role="store"]'),
            fields = Object.create(null),
            scope, pending, loadTimer, writing = false, loaded = false, next = 0;

        root.find('[data-ka]').each(function () {
            fields[this.getAttribute('data-ka')] = $(this);
        });

        function error(message) {
            fields.error.text(message).prop('hidden', !message);
        }

        function requestError(message) {
            fields.status.text('');
            error(message || $t('The import audit request failed. Refresh the page if your Admin session has expired.'));
        }

        function categoryValue() {
            return String(category.val() || '').trim();
        }

        function storeValue() {
            return String(store.val() || '');
        }

        function matches(selected) {
            return selected && selected === scope &&
                selected.category === categoryValue() && selected.store === storeValue();
        }

        function syncControls() {
            var valid = scope.valid,
                busy = !!pending;

            fields.filter.prop('disabled', !valid || writing);
            fields.refresh.prop('disabled', !valid).attr('aria-disabled', String(busy));
            fields.more.prop('hidden', !next).attr('aria-disabled', String(busy));
            fields.checks.attr('aria-busy', String(busy));
            fields.checks.find('[data-ka="recheck"]').attr('aria-disabled', String(busy));
        }

        function cancelRequest() {
            var previous = pending;

            pending = null;
            writing = false;
            if (previous) {
                previous.abort();
            }
        }

        function clearResults() {
            loaded = false;
            next = 0;
            fields.checks.empty();
            fields.status.text('');
        }

        function syncScope() {
            var id, storeId;

            if (matches(scope)) {
                return;
            }

            id = categoryValue();
            storeId = storeValue();
            scope = {category: id, store: storeId, valid: /^[1-9][0-9]*$/.test(id) && /^[1-9][0-9]*$/.test(storeId)};
            cancelRequest();
            window.clearTimeout(loadTimer);
            clearResults();
            error('');
            fields.notice.text('');
            fields.scope.text(scope.valid ? format($t('Category #%1 · %2'),
                [id, store.find('option:selected').text().trim()]) : $t('Select a category and store view above.'));
            syncControls();
            if (scope.valid && element.open) {
                loadTimer = window.setTimeout(function () {
                    loadHistory(0);
                }, 250);
            }
        }

        function send(action, extra, done) {
            var selected = scope,
                request = $.ajax({
                    url: root.attr('data-url'),
                    type: 'POST',
                    dataType: 'json',
                    data: $.extend({
                        form_key: window.FORM_KEY,
                        category: selected.category,
                        store: selected.store,
                        action: action
                    }, extra)
                });

            pending = request;
            writing = action === 'recheck';
            syncControls();

            function finish(callback) {
                if (pending !== request) {
                    return;
                }
                pending = null;
                writing = false;
                if (!matches(selected)) {
                    syncScope();
                    return;
                }
                callback();
                syncControls();
            }

            request.done(function (result) {
                finish(function () {
                    done(result);
                });
            }).fail(function (xhr) {
                finish(function () {
                    requestError(xhr.responseJSON && xhr.responseJSON.message);
                });
            });
        }

        function recheck(check, selected, button) {
            if (config.canRecheck !== true || check.canRecheck !== true ||
                !matches(selected) || pending || !$.contains(element, button)) {
                return;
            }

            error('');
            fields.notice.text('');
            fields.status.text($t('Requesting an order recheck…'));
            send('recheck', {id: check.id}, function (result) {
                if (!result || !result.message) {
                    requestError();
                    return;
                }
                if (document.activeElement === button) {
                    fields.refresh.trigger('focus');
                }
                fields.filter.val('all');
                clearResults();
                fields.notice.text(result.message);
                loadHistory(0);
            });
        }

        function renderCheck(check) {
            var item = $('<li class="ka-check">'),
                heading = $('<div class="ka-heading">').appendTo(item),
                selected = scope;

            $('<span class="ka-state">').attr('data-state', check.state)
                .text(label(states, check.state)).appendTo(heading);
            $('<strong>').text(format($t('Job #%1'), [check.jobId])).appendTo(heading);
            $('<span>').text(label(operations, check.operation)).appendTo(heading);
            $('<span>').text(format($t('Attempt %1'), [check.attempt])).appendTo(heading);
            heading.append(timestamp(check.created));
            $('<p class="ka-counts">').text(format($t('%1 of %2 direct assignments checked'),
                [check.checked, check.total])).appendTo(item);
            if (check.detail) {
                $('<p>').text(check.detail).appendTo(item);
            }
            if (check.views && check.views.length) {
                item.append(viewsDetail(check.views));
            }
            if (config.canRecheck === true && check.canRecheck === true) {
                $('<button class="action-tertiary ka-recheck" type="button" data-ka="recheck">')
                    .text($t('Recheck order'))
                    .attr('aria-label', format($t('Recheck order for job #%1, attempt %2'), [check.jobId, check.attempt]))
                    .on('click', function () {
                        recheck(check, selected, this);
                    }).appendTo(item);
            }

            return item;
        }

        function resultsStatus(count, filter) {
            if (!count) {
                return filter === 'issues' ? $t('No issues found for this selection.') :
                    $t('No import audit checks found for this selection.');
            }
            return count === 1 ? $t('Showing 1 check.') : format($t('Showing %1 checks, newest first.'), [count]);
        }

        function loadHistory(before) {
            var filter = fields.filter.val();

            window.clearTimeout(loadTimer);
            if (!scope.valid || !matches(scope) || !element.open || pending) {
                return;
            }
            error('');
            fields.status.text(before ? $t('Loading older checks…') : $t('Loading import audit history…'));
            send('history', {filter: filter, before: before}, function (result) {
                if (!result || !Array.isArray(result.items)) {
                    requestError(result && result.message);
                    return;
                }
                if (!before) {
                    fields.checks.empty();
                }
                result.items.forEach(function (check) {
                    fields.checks.append(renderCheck(check));
                });
                loaded = true;
                next = result.next || 0;
                fields.status.text(result.message || resultsStatus(fields.checks.children().length, filter));
                if (before && !next && document.activeElement === fields.more[0] && element.open) {
                    fields.status.trigger('focus');
                }
            });
        }

        category.add(store).on('input change', syncScope);
        root.on('toggle', function (event) {
            if (event.target === element && element.open && !loaded) {
                syncScope();
                loadHistory(0);
            }
        });
        fields.filter.on('change', function () {
            if (writing) {
                return;
            }
            syncScope();
            cancelRequest();
            clearResults();
            fields.notice.text('');
            syncControls();
            loadHistory(0);
        });
        fields.refresh.on('click', function () {
            syncScope();
            if (!pending) {
                fields.notice.text('');
                loadHistory(0);
            }
        });
        fields.more.on('click', function () {
            syncScope();
            if (next) {
                loadHistory(next);
            }
        });
        syncScope();
    };
});
