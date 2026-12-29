define(['jquery', 'mage/translate', 'Magento_Ui/js/modal/confirm'], function ($, $t, confirm) {
    'use strict';

    var csvLimit = 8 * 1024 * 1024,
        states = {
            queued: $t('Queued'),
            refreshing: $t('Refreshing indexes'),
            applied: $t('Applied'),
            restoring: $t('Restoring'),
            restored: $t('Restored'),
            cancelled: $t('Cancelled'),
            blocked: $t('Blocked'),
            failed: $t('Failed'),
            attention: $t('Needs attention')
        },
        jobActions = {
            cancel: {
                label: $t('Cancel job'),
                title: $t('Cancel this bulk job?'),
                content: $t('The pending request will be cancelled. Current positions will stay in place.')
            },
            restore: {
                label: $t('Restore positions'),
                title: $t('Queue a restore of the original positions?'),
                content: $t('Cron restores the original positions across store views only if the order is unchanged.')
            },
            retry: {
                label: $t('Retry index refresh'),
                title: $t('Retry indexing for this job?'),
                content: $t('The retry refreshes indexes only.')
            }
        };

    function known(map, key) {
        return Object.prototype.hasOwnProperty.call(map, key) ? map[key] : null;
    }

    function format(phrase, values) {
        return phrase.replace(/%([1-9])/g, function (token, index) {
            return index <= values.length ? String(values[index - 1]) : token;
        });
    }

    function errorText(xhr) {
        if (xhr.responseJSON && xhr.responseJSON.message) {
            return xhr.responseJSON.message;
        }
        if (xhr.status === 413) {
            return $t('The server rejected the request size. Check its upload limits and try again.');
        }

        return $t('Bulk order request failed. Refresh the page if your Admin session has expired.');
    }

    return function (config, element) {
        var root = $(element),
            workspace = root.closest('.kk-merch'),
            category = workspace.find('[data-role="category"]'),
            store = workspace.find('[data-role="store"]'),
            fields = Object.create(null),
            requests = {data: null, jobs: null, write: null},
            scope, csv = '', fileReader, decision, page, jobs, jobsTimer, searchTimer;

        root.find('[data-kb]').each(function () {
            fields[this.getAttribute('data-kb')] = $(this);
        });

        function message(name, value) {
            fields[name].text(value);
            if (name === 'error' || name === 'jobs-error' || name === 'validation-limit') {
                fields[name].prop('hidden', !value);
            }
        }

        function currentScope(selected) {
            return selected === scope && selected.category === String(category.val() || '').trim() &&
                selected.store === String(store.val() || '');
        }

        function canRead() {
            return scope && scope.valid && currentScope(scope) && !requests.write;
        }

        function canApply() {
            return fields.apply && canRead() && decision && decision.writes > 0 && !decision.blocked.length;
        }

        function reason() {
            return fields.reason.val().trim();
        }

        function syncControls() {
            var reading = !!requests.data || !!searchTimer,
                writing = !!requests.write,
                allowed = canRead(),
                reviewing = !!decision && reading;

            fields.export.prop('disabled', !allowed || reading);
            fields.preview.prop('disabled', !allowed || !csv || reading || !!fileReader);
            fields.clear.prop('disabled', writing || (!csv && !fileReader && fields['file-status'].text() === ''));
            fields.file.prop('disabled', writing);
            fields.csv.prop('disabled', writing);
            fields.filter.prop('disabled', writing);
            fields.query.prop('disabled', writing);
            fields.results.attr('aria-busy', String(reviewing));
            fields.previous.attr('aria-disabled', String(!allowed || reading || !page || page.page <= 1));
            fields.next.attr('aria-disabled', String(!allowed || reading || !page || page.page >= page.pages));
            fields.refresh.prop('disabled', !allowed || !!requests.jobs);
            fields.jobs.find('button').prop('disabled', !allowed || reading || !!requests.jobs || !jobs);
            if (fields.apply) {
                fields['apply-fields'].prop('disabled', !canApply() || reading);
                fields.queue.prop('disabled', !canApply() || reading || !reason() || reason().length > 300 ||
                    !fields.confirmed.prop('checked'));
            }
        }

        function cancelRequest(channel) {
            var pending = requests[channel];

            if (pending) {
                requests[channel] = null;
                pending.abort();
            }
        }

        function send(channel, action, extra, done, fail) {
            var selected = scope,
                payload = new FormData(),
                request;

            Object.entries($.extend({
                form_key: window.FORM_KEY,
                category: selected.category,
                store: selected.store,
                action: action
            }, extra)).forEach(function (pair) {
                payload.append(pair[0], pair[1]);
            });

            request = $.ajax({
                url: root.attr('data-url'),
                type: 'POST',
                dataType: 'json',
                processData: false,
                contentType: false,
                data: payload
            });
            requests[channel] = request;
            syncControls();
            request.done(function (result) {
                if (requests[channel] === request && currentScope(selected)) {
                    done(result);
                }
            }).fail(function (xhr, status) {
                if (status !== 'abort' && requests[channel] === request && currentScope(selected)) {
                    fail(xhr);
                }
            }).always(function () {
                if (requests[channel] === request) {
                    requests[channel] = null;
                    syncControls();
                    if (channel === 'write' && !jobs && element.open) {
                        loadJobs();
                    }
                }
            });
        }

        function cancelFile() {
            var pending = fileReader;

            if (pending) {
                fileReader = null;
                pending.abort();
                message('file-status', '');
            }
        }

        function clearReview() {
            decision = null;
            page = null;
            fields.review.prop('hidden', true);
            fields.rows.empty();
            fields.filter.val('all');
            fields.query.val('');
            fields.validation.prop('hidden', true);
            fields['validation-lines'].empty();
            if (fields.apply) {
                fields.reason.val('');
                fields.confirmed.prop('checked', false);
            }
        }

        function clearPreview() {
            window.clearTimeout(searchTimer);
            searchTimer = null;
            cancelRequest('data');
            clearReview();
            message('error', '');
            message('status', '');
        }

        function syncScope() {
            var categoryId = String(category.val() || '').trim(),
                storeId = String(store.val() || '');

            if (scope && scope.category === categoryId && scope.store === storeId) {
                return;
            }

            scope = {
                category: categoryId,
                store: storeId,
                valid: /^[1-9][0-9]*$/.test(categoryId) && /^[1-9][0-9]*$/.test(storeId)
            };
            cancelFile();
            clearPreview();
            cancelRequest('jobs');
            jobs = null;
            fields.jobs.empty();
            message('jobs-error', '');
            message('jobs-status', '');
            message('scope', scope.valid ? format($t('Category #%1 · %2'), [
                scope.category, store.find('option:selected').text().trim()
            ]) : $t('Select a category and store view above.'));
            window.clearTimeout(jobsTimer);
            if (element.open && scope.valid) {
                jobsTimer = window.setTimeout(loadJobs, 300);
            }
            syncControls();
        }

        function setCsv(text) {
            csv = text;
            fields.csv.val(text);
            clearPreview();
            syncControls();
        }

        function selectFile() {
            var file = this.files[0],
                selected = scope,
                reader;

            this.value = '';
            if (!file) {
                return;
            }

            cancelFile();
            setCsv('');
            message('file-status', '');
            if (file.size > csvLimit) {
                message('error', $t('Choose a CSV file of 8 MiB or less.'));
                return;
            }

            reader = new FileReader();
            fileReader = reader;
            message('file-status', $t('Reading CSV file…'));
            syncControls();
            reader.onload = function () {
                var text;

                if (fileReader !== reader || !currentScope(selected)) {
                    return;
                }

                fileReader = null;
                try {
                    text = new TextDecoder('utf-8', {fatal: true, ignoreBOM: true}).decode(reader.result);
                } catch (error) {
                    message('file-status', '');
                    message('error', $t('Save the file as UTF-8 CSV and choose it again.'));
                    syncControls();
                    return;
                }
                if (/\r(?!\n)/.test(text)) {
                    message('file-status', '');
                    message('error', $t('Use LF or CRLF line endings and choose the file again.'));
                    syncControls();
                    return;
                }

                setCsv(text);
                message('file-status', format($t('Loaded %1'), [file.name]));
                syncControls();
            };
            reader.onerror = function () {
                if (fileReader === reader && currentScope(selected)) {
                    fileReader = null;
                    message('file-status', '');
                    message('error', $t('The CSV file could not be read. Choose it again.'));
                    syncControls();
                }
            };
            reader.readAsArrayBuffer(file);
        }

        function download() {
            var categoryId;

            syncScope();
            if (!canRead() || requests.data || searchTimer) {
                return;
            }

            categoryId = scope.category;
            message('error', '');
            message('status', $t('Preparing CSV export…'));
            send('data', 'export', {}, function (result) {
                var url, link;

                if (!result || typeof result.csv !== 'string') {
                    message('status', '');
                    message('error', $t('Refresh the page and sign in again.'));
                    return;
                }

                url = URL.createObjectURL(new Blob([result.csv], {type: 'text/csv;charset=utf-8'}));
                link = $('<a>').attr({href: url, download: 'category-' + categoryId + '-order.csv'})
                    .appendTo(document.body);
                link[0].click();
                link.remove();
                window.setTimeout(function () {
                    URL.revokeObjectURL(url);
                }, 10000);
                message('status', format($t('Started exporting %1 products.'), [result.count]));
            }, function (xhr) {
                message('status', '');
                message('error', errorText(xhr));
            });
        }

        function renderErrors(result) {
            var list = fields['validation-lines'].empty();

            message('validation-title', format($t('%1 CSV errors'), [result.errorCount]));
            message('validation-limit', result.errorCount > result.errors.length ?
                format($t('Showing the first %1 errors.'), [result.errors.length]) : '');
            result.errors.forEach(function (item) {
                $('<li>').text(item.line > 0 ? format($t('Line %1 · %2'), [item.line, item.message]) : item.message)
                    .appendTo(list);
            });
            fields.validation.prop('hidden', false).trigger('focus');
        }

        function renderReview(result, initial) {
            var rows = fields.rows.empty(),
                blocked = fields.blocked.empty();

            ['total', 'pinned', 'moved', 'writes'].forEach(function (key) {
                fields[key].text(result[key]);
            });
            result.blocked.forEach(function (detail) {
                $('<li>').text(detail).appendTo(blocked);
            });
            blocked.prop('hidden', !result.blocked.length);
            if (fields.apply) {
                message('apply-status', result.blocked.length ? $t('Resolve the blocking conditions and preview again.') :
                    (result.writes > 0 ? '' : $t('This order requires no position writes.')));
                if (result.blocked.length) {
                    fields.confirmed.prop('checked', false);
                }
            }
            result.rows.forEach(function (item) {
                var row = $('<tr>').appendTo(rows);

                $('<th scope="row">').text(item.sku).appendTo(row);
                [item.from, item.to, item.position, item.target, item.line > 0 ? item.line : '—']
                    .forEach(function (value) {
                        $('<td>').text(value).appendTo(row);
                    });
            });
            fields['review-title'].text(format($t('Order preview · %1'), [result.categoryName]));
            fields.range.text(result.matches > 0 ? format($t('Page %1 of %2 · %3 matches'), [
                result.page, result.pages, result.matches
            ]) : $t('No matching products.'));
            fields.review.prop('hidden', false);
            if (initial) {
                fields['review-title'].trigger('focus');
            }
        }

        function previewFailed(result, error) {
            clearReview();
            message('status', '');
            message('error', '');
            if (result && Array.isArray(result.errors)) {
                renderErrors(result);
            } else {
                message('error', error);
                fields.error.trigger('focus');
            }
        }

        function preview(number, saved) {
            var text = saved ? saved.csv : csv;

            syncScope();
            if (!canRead() || !text || fileReader || (saved && saved !== decision)) {
                return;
            }

            cancelRequest('data');
            message('error', '');
            message('status', saved ? '' : $t('Checking CSV and comparing positions…'));
            if (saved) {
                fields.range.text($t('Loading matching products…'));
            }
            send('data', 'preview', {
                csv: text,
                revision: saved ? saved.revision : '',
                page: number,
                filter: fields.filter.val(),
                q: fields.query.val().trim()
            }, function (result) {
                message('status', '');
                if (!result || !result.revision || !Array.isArray(result.rows) || !Array.isArray(result.blocked)) {
                    previewFailed(result, $t('Refresh the page and sign in again.'));
                    return;
                }
                if (saved && saved.revision !== result.revision) {
                    previewFailed(null, $t('The category order changed. Preview the CSV again.'));
                    return;
                }

                decision = saved || {csv: text, revision: result.revision};
                decision.writes = result.writes;
                decision.blocked = result.blocked;
                page = result;
                renderReview(result, !saved);
            }, function (xhr) {
                previewFailed(xhr.responseJSON, errorText(xhr));
            });
        }

        function filterPage(delay) {
            var saved = decision;

            if (!saved) {
                return;
            }
            cancelRequest('data');
            window.clearTimeout(searchTimer);
            fields.range.text($t('Loading matching products…'));
            searchTimer = window.setTimeout(function () {
                searchTimer = null;
                preview(1, saved);
                syncControls();
            }, delay);
            syncControls();
        }

        function renderJobs(result) {
            var list = fields.jobs.empty();

            jobs = result.jobs;
            jobs.forEach(function (job) {
                var item = $('<li class="kb-job">').appendTo(list),
                    heading = $('<div class="kb-job-heading">').appendTo(item),
                    buttons = $('<div class="kb-job-actions">'),
                    state = known(states, job.state),
                    created = String(job.created || '').replace('T', ' ').replace(/(?:Z|\+00:00)$/, '').trim();

                $('<strong>').text(format($t('Job #%1'), [job.id])).appendTo(heading);
                $('<span class="kb-job-state">').attr('data-state', state ? job.state : '')
                    .text(state || $t('Unknown state')).appendTo(heading);
                $('<time class="kb-help">').attr('datetime', job.created)
                    .text(format($t('%1 UTC'), [created])).appendTo(heading);
                $('<p class="kb-help">').text(format($t('Products: %1 · Position writes: %2'), [
                    job.total, job.writes
                ])).appendTo(item);
                $('<p>').text(job.reason).appendTo(item);
                if (job.detail) {
                    $('<p class="kb-help">').text(job.detail).appendTo(item);
                }
                if (fields.apply && Array.isArray(job.actions)) {
                    job.actions.forEach(function (action) {
                        var command = known(jobActions, action);

                        if (command) {
                            $('<button class="action-secondary" type="button">').text(command.label)
                                .on('click', function () {
                                    confirmJob(job, action, command);
                                }).appendTo(buttons);
                        }
                    });
                }
                if (buttons.children().length) {
                    buttons.appendTo(item);
                }
            });
            message('jobs-status', result.message || (jobs.length ? $t('Job list refreshed.') : $t('No bulk jobs yet.')));
        }

        function loadJobs() {
            window.clearTimeout(jobsTimer);
            if (!canRead() || requests.jobs) {
                return;
            }

            message('jobs-error', '');
            message('jobs-status', $t('Loading bulk jobs…'));
            send('jobs', 'jobs', {}, function (result) {
                if (result && Array.isArray(result.jobs)) {
                    renderJobs(result);
                } else {
                    jobs = null;
                    message('jobs-status', '');
                    message('jobs-error', $t('Refresh the page and sign in again.'));
                }
            }, function (xhr) {
                jobs = null;
                message('jobs-status', '');
                message('jobs-error', errorText(xhr));
            });
        }

        function write(action, payload) {
            cancelRequest('jobs');
            jobs = null;
            message('jobs-error', '');
            message('jobs-status', $t('Sending bulk job request…'));
            message('error', '');
            send('write', action, payload, function (result) {
                clearPreview();
                if (result && Array.isArray(result.jobs)) {
                    renderJobs(result);
                    fields['jobs-status'].trigger('focus');
                } else {
                    message('error', $t('Refresh jobs to check whether Magento accepted the request.'));
                }
            }, function (xhr) {
                clearPreview();
                message('error', errorText(xhr));
                fields.error.trigger('focus');
            });
        }

        function confirmJob(job, action, command) {
            var selected = scope,
                snapshot = jobs;

            confirm({
                title: command.title,
                content: command.content,
                actions: {
                    confirm: function () {
                        if (currentScope(selected) && canRead() && snapshot === jobs && jobs &&
                            !requests.jobs && !requests.data && !searchTimer) {
                            write(action, {id: job.id});
                        }
                    }
                }
            });
        }

        category.on('input change', syncScope);
        store.on('change', syncScope);
        root.on('toggle', function (event) {
            if (event.target === element && element.open) {
                syncScope();
                if (!jobs) {
                    loadJobs();
                }
            }
        });
        fields.export.on('click', download);
        fields.refresh.on('click', function () {
            syncScope();
            loadJobs();
        });
        fields.file.on('change', selectFile);
        fields.csv.on('input', function () {
            cancelFile();
            csv = this.value;
            message('file-status', '');
            clearPreview();
            syncControls();
        });
        fields.clear.on('click', function () {
            cancelFile();
            message('file-status', '');
            setCsv('');
            fields.csv.trigger('focus');
        });
        fields.editor.on('submit', function (event) {
            event.preventDefault();
            if (!fields.preview.prop('disabled')) {
                clearPreview();
                if (new Blob([csv]).size > csvLimit) {
                    message('error', $t('Enter 8 MiB of CSV text or less.'));
                    return;
                }
                preview(1, null);
            }
        });
        fields.filter.on('change', function () {
            filterPage(0);
        });
        fields.query.on('input', function () {
            filterPage(300);
        });
        [['previous', -1], ['next', 1]].forEach(function (control) {
            fields[control[0]].on('click', function () {
                if (page && this.getAttribute('aria-disabled') !== 'true') {
                    preview(page.page + control[1], decision);
                }
            });
        });
        if (fields.apply) {
            fields.reason.on('input', syncControls);
            fields.confirmed.on('change', syncControls);
            fields.apply.on('submit', function (event) {
                event.preventDefault();
                syncScope();
                if (canApply() && !fields.queue.prop('disabled')) {
                    write('queue', {csv: decision.csv, revision: decision.revision, reason: reason(), confirmed: '1'});
                }
            });
        }
        syncScope();
    };
});
