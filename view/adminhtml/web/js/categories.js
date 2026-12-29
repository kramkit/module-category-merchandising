define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    return function (config, element) {
        var root = $(element),
            picker = root.find('[data-role="category-picker"]'),
            store = root.find('[data-role="store"]'),
            category = root.find('[data-role="category"]'),
            request, timer, sequence = 0, trail = [], query = '', next = 0,
            selectedId = 0, selectedName = '',
            input, browse, panel, trailNode, list, status, more, selection;

        if (!picker.length) {
            return;
        }

        picker.addClass('kk-category-picker');
        $('<label class="kk-category-label" for="kk-category-search">')
            .text($t('Find a category')).appendTo(picker);
        input = $('<input type="search" class="admin__control-text kk-category-search">')
            .attr({'id': 'kk-category-search', 'placeholder': $t('Search by name or ID')});
        browse = $('<button type="button" class="kk-category-browse">')
            .attr('aria-expanded', 'false').text($t('Browse tree'));
        $('<div class="kk-category-tools">').append(input, browse).appendTo(picker);
        selection = $('<div class="kk-category-selection" aria-live="polite">').appendTo(picker);
        panel = $('<div class="kk-category-panel" hidden>').appendTo(picker);
        trailNode = $('<nav class="kk-category-trail">').attr('aria-label', $t('Category path')).appendTo(panel);
        list = $('<ul class="kk-category-list">').appendTo(panel);
        status = $('<div class="kk-category-status" role="status" aria-live="polite">').appendTo(panel);
        more = $('<button type="button" class="kk-category-more" hidden>').text($t('Load more')).appendTo(panel);

        function cancel() {
            sequence += 1;
            window.clearTimeout(timer);
            if (request) {
                request.abort();
                request = null;
            }
        }

        function close() {
            cancel();
            panel.prop('hidden', true);
            browse.attr('aria-expanded', 'false');
        }

        function open() {
            panel.prop('hidden', false);
            browse.attr('aria-expanded', 'true');
        }

        function renderTrail() {
            trailNode.empty().prop('hidden', !!query);
            trail.forEach(function (item, index) {
                if (index) {
                    $('<span aria-hidden="true">').text(' / ').appendTo(trailNode);
                }
                if (index === trail.length - 1) {
                    $('<span aria-current="location" tabindex="-1">').text(item.name).appendTo(trailNode);
                } else {
                    $('<button type="button">').text(item.name).on('click', function () {
                        trail = trail.slice(0, index + 1);
                        load(false, true);
                    }).appendTo(trailNode);
                }
            });
        }

        function choose(item) {
            selectedId = item.id;
            selectedName = item.name;
            category.val(item.id).trigger('input').trigger('change');
            selection.text($t('Selected · %1').replace('%1', item.name + ' (#' + item.id + ')'));
            input.val('');
            query = '';
            close();
            category.trigger('focus');
        }

        function row(item) {
            var entry = $('<li class="kk-category-item">'),
                chooseButton = $('<button type="button" class="kk-category-choose">'),
                details = $('<span class="kk-category-details">');

            $('<strong>').text(item.name + ' (#' + item.id + ')').appendTo(chooseButton);
            $('<small>').text(item.path).appendTo(details);
            chooseButton.append(details).on('click', function () {
                choose(item);
            }).appendTo(entry);
            if (item.hasChildren) {
                $('<button type="button" class="kk-category-children">')
                    .attr('aria-label', $t('Browse children of %1').replace('%1', item.name))
                    .text($t('Children')).on('click', function () {
                        query = '';
                        input.val('');
                        trail = item.ancestors.slice();
                        trail.push({id: item.id, name: item.name});
                        load(false, true);
                    }).appendTo(entry);
            }
            return entry;
        }

        var lastRoot;

        function load(append, focusTrail) {
            var current, parent, firstNew = list.children().length;

            cancel();
            current = sequence;
            open();
            parent = !query && trail.length ? trail[trail.length - 1].id : 0;
            if (!append) {
                next = 0;
                list.empty();
            }
            more.prop('hidden', true);
            status.text($t('Loading categories…'));
            request = $.ajax({
                url: root.attr('data-categories'),
                type: 'POST',
                dataType: 'json',
                data: {form_key: window.FORM_KEY, store: store.val(), parent: parent, query: query, after: next}
            }).done(function (result) {
                if (current !== sequence) {
                    return;
                }
                if (!result || !Array.isArray(result.items) || !result.root) {
                    status.text($t('Refresh the page and sign in again.'));
                    return;
                }
                lastRoot = result.root;
                if (!trail.length) {
                    trail.push(lastRoot);
                }
                renderTrail();
                result.items.forEach(function (item) {
                    list.append(row(item));
                });
                next = result.next;
                status.text(list.children().length ? '' : $t('No matching categories.'));
                more.text($t('Load more')).prop('hidden', !result.more);
                if (focusTrail) {
                    trailNode.find('[aria-current]').trigger('focus');
                } else if (append) {
                    list.children().eq(firstNew).find('button').first().trigger('focus');
                }
            }).fail(function (xhr, state) {
                if (current === sequence && state !== 'abort') {
                    status.text(xhr.responseJSON && xhr.responseJSON.message ||
                        $t('Category search failed. Please try again.'));
                    more.text($t('Try again')).prop('hidden', false);
                }
            }).always(function () {
                if (current === sequence) {
                    request = null;
                }
            });
        }

        input.on('input', function () {
            cancel();
            query = input.val().trim();
            trail = lastRoot ? [lastRoot] : [];
            next = 0;
            list.empty();
            more.prop('hidden', true);
            open();
            renderTrail();
            status.text($t('Loading categories…'));
            timer = window.setTimeout(function () {
                load(false);
            }, 300);
        }).on('keydown', function (event) {
            if (event.key === 'ArrowDown' && !panel.prop('hidden')) {
                list.find('button').first().trigger('focus');
                event.preventDefault();
            }
        });
        browse.on('click', function () {
            if (!panel.prop('hidden')) {
                close();
                return;
            }
            query = '';
            input.val('');
            trail = lastRoot ? [lastRoot] : [];
            load(false);
        });
        more.on('click', function () {
            load(!!next);
        });
        picker.on('keydown', function (event) {
            var buttons, index;

            if (event.key === 'Escape' && !panel.prop('hidden')) {
                close();
                input.trigger('focus');
                event.preventDefault();
            } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                buttons = list.find('button');
                index = buttons.index(event.target);
                if (index >= 0) {
                    buttons.eq(Math.max(0, index + (event.key === 'ArrowDown' ? 1 : -1))).trigger('focus');
                    event.preventDefault();
                }
            }
        });
        store.on('change', function () {
            close();
            trail = [];
            lastRoot = null;
            selectedId = 0;
            selectedName = '';
            query = '';
            next = 0;
            input.val('');
            selection.empty();
        });
        category.on('input change', function () {
            if (Number(category.val()) !== selectedId) {
                selectedId = 0;
                selectedName = '';
                selection.empty();
            } else if (selectedName) {
                selection.text($t('Selected · %1').replace('%1', selectedName + ' (#' + selectedId + ')'));
            }
        });
    };
});
