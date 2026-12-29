define([
    'jquery',
    'mage/translate',
    'Magento_Ui/js/modal/confirm'
], function ($, $t, confirm) {
    'use strict';

    var pageSize = 12,
        states = {
            draft: $t('Draft'),
            approved: $t('Approved'),
            scheduled: $t('Scheduled'),
            active: $t('Active'),
            ended: $t('Ended'),
            cancelled: $t('Cancelled'),
            missed: $t('Missed'),
            blocked: $t('Blocked'),
            conflict: $t('Conflict'),
            stopped: $t('Stopped')
        },
        readiness = {
            none: $t('Verification not started'),
            pending: $t('Verification pending'),
            verified: $t('Verified'),
            review: $t('Needs review'),
            failed: $t('Verification failed')
        },
        commands = {
            approve: {
                label: $t('Approve'),
                title: $t('Approve campaign draft?'),
                text: $t('Approval accepts the saved order and window. Scheduling is a separate step.')
            },
            schedule: {
                label: $t('Schedule'),
                title: $t('Schedule this campaign?'),
                text: $t('On its scheduled runs, cron will apply this order and restore the prior order.')
            },
            cancel: {
                label: $t('Cancel campaign'),
                title: $t('Cancel this campaign?'),
                text: $t('The saved campaign will no longer be eligible to run.')
            },
            stop: {
                label: $t('Stop and restore'),
                title: $t('Stop this campaign and restore the prior order?'),
                text: $t('Magento will check for intervening changes before restoring the prior positions.')
            },
            retry: {
                label: $t('Retry verification'),
                title: $t('Retry storefront verification?'),
                text: $t('Magento will check the campaign order again.')
            },
            release: {
                label: $t('Release conflict'),
                title: $t('Release the campaign conflict?'),
                text: $t('This closes the conflict and keeps the current positions, including external changes.')
            }
        };

    function known(map, key) {
        return Object.prototype.hasOwnProperty.call(map, key) ? map[key] : null;
    }

    function dateTime(value) {
        return String(value || '').slice(0, 16).replace('T', ' ');
    }

    function orderResult(result) {
        return result && result.revision && Array.isArray(result.rows) && Array.isArray(result.blocked) &&
            Array.isArray(result.warnings) && Array.isArray(result.views);
    }

    return function (config, element) {
        var root = $(element),
            board = root.closest('.kk-merch'),
            store = board.find('[data-role="store"]'),
            category = board.find('[data-role="category"]'),
            active, calendar, review, offset = 0, busy = false, loadQueued = false, stale = false;

        function field(name) {
            return root.find('[data-kc="' + name + '"]');
        }

        function message(name, value) {
            field(name).text(value).prop('hidden', !value);
        }

        function scopeMatches() {
            return active && !active.restore && active.category === Number(category.val()) &&
                active.store === Number(store.val());
        }

        function locked() {
            return busy || board.attr('aria-busy') === 'true' || !scopeMatches();
        }

        function canDesign() {
            return calendar && calendar.permissions.design && active && !!active.selection && !stale;
        }

        function canSave() {
            return !locked() && canDesign() && review && review.definition && review.selection === active.selection &&
                !review.result.blocked.length;
        }

        function syncControls() {
            var disabled = locked();

            field('refresh').prop('disabled', disabled);
            field('editor-fields').prop('disabled', disabled || !canDesign());
            field('items').find('button').prop('disabled', disabled || stale);
            field('save').prop('disabled', !canSave());
        }

        function clearReview() {
            review = null;
            offset = 0;
            field('review').prop('hidden', true);
            syncControls();
        }

        function request(action, extra, valid, done, writing) {
            var scope = active;

            if (locked()) {
                return;
            }
            busy = true;
            root.attr('aria-busy', 'true');
            board.trigger('merch:busy', [true]);
            syncControls();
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
                    action: action,
                    form_key: window.FORM_KEY,
                    category: scope.category,
                    store: scope.store
                }, extra)
            }).always(function () {
                busy = false;
                root.removeAttr('aria-busy');
                board.trigger('merch:busy', [false]);
                syncControls();
            }).done(function (result) {
                if (scope !== active || !scopeMatches()) {
                    return;
                }
                if (valid(result)) {
                    done(result);
                } else {
                    stale = true;
                    clearReview();
                    message('error', $t('Refresh the page and sign in again.'));
                }
            }).fail(function (xhr) {
                var error = xhr.responseJSON && xhr.responseJSON.message,
                    rebuildDraft = action === 'create' && [409, 422].includes(xhr.status);

                if (scope !== active || !scopeMatches()) {
                    return;
                }
                stale = !rebuildDraft && (action === 'load' || writing || xhr.status === 409 || xhr.status === 403);
                if (stale || rebuildDraft) {
                    clearReview();
                }
                if (xhr.status === 409) {
                    error = error || (rebuildDraft ? $t('Preview the campaign again.') :
                        $t('The campaign changed. Refresh the calendar before trying again.'));
                }
                message('error', error || $t('Check your connection and permissions, then try again.'));
                syncControls();
            });
        }

        function storeName(id) {
            var option = store.find('option').filter(function () {
                return Number(this.value) === Number(id);
            }).first();

            return option.length ? option.text().trim() : $t('Store view #%1').replace('%1', id);
        }

        function itemLine(label, value, parent) {
            $('<div>').append($('<dt>').text(label), $('<dd>').text(String(value))).appendTo(parent);
        }

        function change(item, action) {
            var command = commands[action], saved = calendar;

            if (locked() || stale) {
                return;
            }
            confirm({
                title: command.title,
                content: command.text,
                actions: {
                    confirm: function () {
                        if (saved === calendar && !stale) {
                            write(action, {id: item.id, version: item.version});
                        }
                    }
                }
            });
        }

        function itemCard(item) {
            var state = known(states, item.state),
                verification = known(readiness, item.readiness),
                card = $('<li class="kc-card">').attr('data-state', state ? item.state : ''),
                dates = $('<div class="kc-card-dates">').appendTo(card),
                content = $('<div class="kc-card-content">').appendTo(card),
                heading = $('<div class="kc-card-heading">').appendTo(content),
                badges = $('<div class="kc-badges">'),
                metadata = $('<dl class="kc-metadata">'),
                buttons = $('<div class="kc-actions">');

            $('<time>').attr('datetime', item.start).text(dateTime(item.start)).appendTo(dates);
            $('<div>').text($t('Ends %1').replace('%1', dateTime(item.end))).appendTo(dates);
            $('<div class="kc-muted">').text(item.timezone).appendTo(dates);
            $('<h4>').text(item.name).appendTo(heading);
            $('<span class="kc-badge">').text(state || $t('Unknown state')).appendTo(badges);
            if (verification && item.readiness !== 'none') {
                $('<span class="kc-badge kc-readiness">').attr('data-readiness', item.readiness)
                    .text(verification).appendTo(badges);
            }
            heading.append(badges);
            $('<p class="kc-muted">').text($t('Campaign #%1 · Version %2 · %3')
                .replace('%1', item.id).replace('%2', item.version).replace('%3', storeName(item.storeId)))
                .appendTo(content);
            if (item.reason) {
                $('<p>').text(item.reason).appendTo(content);
            }
            itemLine($t('Primary SKU'), item.primary, metadata);
            if (item.backup) {
                itemLine($t('Backup SKU'), item.backup, metadata);
            }
            if (item.selected) {
                itemLine($t('Applied SKU'), item.selected, metadata);
            }
            if (item.owner) {
                itemLine($t('Created by'), $t('Admin #%1').replace('%1', item.owner), metadata);
            }
            if (item.approver) {
                itemLine($t('Approved by'), $t('Admin #%1').replace('%1', item.approver), metadata);
            }
            if (item.scheduler) {
                itemLine($t('Scheduled by'), $t('Admin #%1').replace('%1', item.scheduler), metadata);
            }
            if (item.attempts) {
                itemLine($t('Attempts'), item.attempts, metadata);
            }
            content.append(metadata);
            if (item.detail) {
                $('<p class="kc-item-detail">').text(item.detail).appendTo(content);
            }

            $('<button type="button" class="action-tertiary">').text($t('Inspect saved order'))
                .on('click', function () {
                    clearReview();
                    request('inspect', {id: item.id, version: item.version}, orderResult, function (result) {
                        showReview(result, null, item);
                    });
                }).appendTo(buttons);
            (item.actions || []).forEach(function (action) {
                var command = known(commands, action);

                if (command) {
                    $('<button type="button" class="action-secondary">').text(command.label)
                        .on('click', function () {
                            change(item, action);
                        }).appendTo(buttons);
                }
            });
            content.append(buttons);
            return card;
        }

        function renderCalendar(result) {
            var items = field('items').empty(),
                scheduled = 0,
                running = 0;

            calendar = result;
            stale = false;
            result.items.forEach(function (item) {
                items.append(itemCard(item));
                running += Number(item.state === 'active');
                scheduled += Number(item.state === 'scheduled');
            });
            field('summary').text($t('%1 active · %2 scheduled').replace('%1', running).replace('%2', scheduled));
            field('clock').text($t('Store timezone %1 · Calendar refreshed at %2')
                .replace('%1', result.timezone).replace('%2', dateTime(result.now)));
            field('items').prop('hidden', !result.items.length);
            field('empty').prop('hidden', !!result.items.length);
            field('compose').prop('hidden', !result.permissions.design);
            field('read-only').prop('hidden', !!result.permissions.design);
            syncControls();
        }

        function flushLoad() {
            if (!loadQueued || locked() || !root.prop('open')) {
                return;
            }
            loadQueued = false;
            request('load', {}, function (result) {
                return result && result.permissions && result.timezone && Array.isArray(result.items);
            }, renderCalendar);
        }

        function write(action, extra) {
            request(action, extra, function (result) {
                return result && typeof result.message === 'string';
            }, function (result) {
                clearReview();
                if (action === 'create') {
                    field('editor')[0].reset();
                    field('compose').prop('open', false);
                }
                message('notice', result.message);
                stale = true;
                loadQueued = true;
                syncControls();
                if (action === 'stop') {
                    board.trigger('merch:changed');
                }
                flushLoad();
            }, true);
        }

        function alertList(name, entries) {
            var list = field(name).empty().prop('hidden', !entries.length);

            entries.forEach(function (entry) {
                $('<li>').text(entry).appendTo(list);
            });
        }

        function renderPage() {
            var rows = field('rows').empty(),
                term = field('find').val().trim().toLocaleLowerCase(),
                matches = review.result.rows.filter(function (row) {
                    return (row.sku + ' ' + row.name).toLocaleLowerCase().includes(term);
                }),
                count = matches.length,
                stop = Math.min(offset + pageSize, count);

            matches.slice(offset, stop).forEach(function (row) {
                var line = $('<tr>').appendTo(rows),
                    product = $('<th scope="row">').text(row.name).appendTo(line);

                $('<div class="kc-muted">').text(row.sku).appendTo(product);
                $('<td>').text(row.from).appendTo(line);
                $('<td>').text(row.to).toggleClass('kc-slot-one', Number(row.to) === 1).appendTo(line);
                if (review.result.backup) {
                    $('<td>').text(row.fallback == null ? '—' : row.fallback)
                        .toggleClass('kc-slot-one', Number(row.fallback) === 1).appendTo(line);
                }
            });
            field('range').text(count ? $t('%1–%2 of %3').replace('%1', offset + 1)
                .replace('%2', stop).replace('%3', count) : '');
            field('no-results').prop('hidden', count !== 0);
            field('previous').prop('disabled', offset === 0);
            field('next').prop('disabled', stop === count);
        }

        function showHistory(events) {
            var target = field('events').empty(),
                labels = {
                    create: $t('Draft saved'), approve: $t('Approved'), schedule: $t('Scheduled'),
                    primary: $t('Primary applied'), backup: $t('Backup applied'), retry: $t('Verification requested'),
                    verify: $t('Listing checked'), hold: $t('Intervention required'), release: $t('Released'),
                    cancel: $t('Cancelled'), abort: $t('Stopped for stock'), expire: $t('Expired'),
                    stop: $t('Stopped'), missed: $t('Missed window'), timeout: $t('Check timed out')
                };

            field('history').prop({hidden: !events.length, open: false});
            events.forEach(function (entry) {
                var line = $('<li>').appendTo(target);

                $('<strong>').text(known(labels, entry.operation) || known(states, entry.state)).appendTo(line);
                $('<span class="kc-muted">').text($t('Revision %1 · Admin #%2 · %3')
                    .replace('%1', entry.version).replace('%2', entry.actor).replace('%3', entry.time)).appendTo(line);
                if (entry.detail) {
                    $('<div>').text(entry.detail).appendTo(line);
                }
            });
        }

        function showReview(result, definition, item) {
            var primaryChanges = 0,
                backupChanges = 0,
                skus = $t('Primary SKU %1').replace('%1', result.primary);

            review = {result: result, definition: definition, selection: active.selection};
            showHistory(result.events || []);
            offset = 0;
            field('find').val('');
            field('review-title').text(item ? $t('Saved order for %1').replace('%1', item.name) :
                $t('Campaign order preview'));
            field('review-window').text($t('%1 to %2 UTC · Store timezone %3')
                .replace('%1', dateTime(result.startUtc)).replace('%2', dateTime(result.endUtc))
                .replace('%3', result.timezone));
            if (result.backup) {
                skus += ' · ' + $t('Backup SKU %1').replace('%1', result.backup);
            }
            field('review-skus').text(skus);
            message('views', result.views.length ? $t('Affected store views %1').replace('%1', result.views.join(', ')) :
                '');
            alertList('blocked', result.blocked);
            alertList('warnings', result.warnings);
            result.rows.forEach(function (row) {
                primaryChanges += Number(Number(row.from) !== Number(row.to));
                backupChanges += Number(row.fallback != null && Number(row.from) !== Number(row.fallback));
            });
            field('count-products').text(result.rows.length);
            field('count-primary').text(primaryChanges);
            field('count-backup').text(backupChanges);
            field('fallback-column').add(field('fallback-count')).prop('hidden', !result.backup);
            field('save-panel').prop('hidden', !definition);
            renderPage();
            syncControls();
            field('review').prop('hidden', false).trigger('focus');
        }

        board.on('merch:loaded', function (event, data) {
            var next = {
                    category: Number(data.categoryId),
                    store: Number(data.storeId),
                    restore: !!data.restore || !!data.period,
                    selection: data.settings ? JSON.stringify(data.settings) : '',
                    lastId: data.lastId
                },
                switched = !active || active.category !== next.category || active.store !== next.store,
                changed = switched || active.restore !== next.restore || active.lastId !== next.lastId ||
                    active.selection !== next.selection;

            if (changed) {
                active = next;
                clearReview();
            }
            root.prop('hidden', next.restore);
            if (switched) {
                calendar = null;
                stale = false;
                field('editor')[0].reset();
                field('compose').prop({open: false, hidden: true});
                field('items').empty().prop('hidden', true);
                field('empty').add(field('read-only')).prop('hidden', true);
                field('clock').add(field('summary')).text('');
                message('notice', '');
                message('error', '');
                loadQueued = true;
            }
            syncControls();
            flushLoad();
        });
        store.add(category).on('input change', function () {
            if (!scopeMatches()) {
                active = null;
                clearReview();
            }
        });
        // The board also manages aria-busy for its own requests.
        new MutationObserver(function () {
            syncControls();
            flushLoad();
        }).observe(board[0], {attributes: true, attributeFilter: ['aria-busy']});
        root.on('toggle', function (event) {
            if (event.target !== element || !root.prop('open')) {
                return;
            }
            loadQueued = true;
            clearReview();
            flushLoad();
        });
        field('refresh').on('click', function () {
            loadQueued = true;
            clearReview();
            flushLoad();
        });
        field('editor').on('input change', clearReview).on('submit', function (event) {
            var definition = {};

            event.preventDefault();
            if (locked() || !canDesign()) {
                return;
            }
            ['name', 'reason', 'start', 'end', 'primary', 'backup'].forEach(function (name) {
                definition[name] = field(name).val().trim();
            });
            definition = JSON.stringify(definition);
            clearReview();
            request('preview', {definition: definition, selection: active.selection}, orderResult, function (result) {
                showReview(result, definition, null);
            });
        });
        field('save').on('click', function () {
            if (canSave()) {
                write('create', {
                    definition: review.definition,
                    selection: review.selection,
                    revision: review.result.revision
                });
            }
        });
        field('close-review').on('click', function () {
            clearReview();
            field('refresh').trigger('focus');
        });
        field('find').on('input', function () {
            offset = 0;
            renderPage();
        });
        field('previous').on('click', function () {
            offset -= pageSize;
            renderPage();
        });
        field('next').on('click', function () {
            offset += pageSize;
            renderPage();
        });
    };
});
