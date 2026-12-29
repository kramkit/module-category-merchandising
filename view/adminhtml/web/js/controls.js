define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    return function (element, pin, changePage) {
        var root = $(element),
            host = root.find('[data-role="view-controls"]'),
            grid = root.find('[data-role="grid"]'),
            compact = false,
            pending,
            currentBoard,
            announcementTimer,
            modes,
            message,
            announcement,
            pagers = [];

        function createPager(position) {
            var nav = $('<nav class="km-pager">').attr('aria-label', $t('Product pages')),
                previous = $('<button type="button">').text($t('Previous')).appendTo(nav),
                label = $('<label>').text($t('Page')).appendTo(nav),
                select = $('<select class="admin__control-select">').appendTo(label),
                next = $('<button type="button">').text($t('Next')).appendTo(nav),
                count = $('<span class="km-page-count">').appendTo(nav),
                state = {page: 1, pages: 1};

            if (position === 'before') {
                nav.insertBefore(grid);
                count.attr({'role': 'status', 'aria-live': 'polite', 'aria-atomic': 'true'});
            } else {
                nav.insertAfter(grid);
            }
            previous.on('click', function () {
                changePage(state.page - 1);
                if (previous.prop('disabled')) {
                    select.trigger('focus');
                }
            });
            next.on('click', function () {
                changePage(state.page + 1);
                if (next.prop('disabled')) {
                    select.trigger('focus');
                }
            });
            select.on('change', function () {
                changePage(Number(select.val()));
            });
            pagers.push({nav: nav, previous: previous, next: next, select: select, count: count, state: state});
        }

        function updatePagers(paging, totalProducts) {
            pagers.forEach(function (pager) {
                var pageNumber;

                pager.state.page = paging.page;
                pager.state.pages = paging.pages;
                pager.nav.prop('hidden', totalProducts <= 24);
                if (pager.select.children().length !== paging.pages) {
                    pager.select.empty();
                    for (pageNumber = 1; pageNumber <= paging.pages; pageNumber++) {
                        $('<option>').val(pageNumber).text(pageNumber).appendTo(pager.select);
                    }
                }
                pager.select.val(paging.page);
                pager.previous.prop('disabled', paging.page <= 1);
                pager.next.prop('disabled', paging.page >= paging.pages);
                pager.count.text($t('Showing %1–%2 of %3 products').replace('%1', paging.first)
                    .replace('%2', paging.last).replace('%3', paging.total));
            });
        }

        function initialize() {
            if (modes) {
                return;
            }

            modes = $('<div class="km-view-modes" role="group">')
                .attr('aria-label', $t('Product view'))
                .appendTo(host);
            $('<span>').text($t('View')).appendTo(modes);
            $('<button type="button" data-view="cards">').text($t('Cards')).appendTo(modes);
            $('<button type="button" data-view="list">').text($t('Compact list')).appendTo(modes);
            modes.on('click', 'button', function () {
                compact = $(this).attr('data-view') === 'list';
                applyView();
            });
            message = $('<div class="km-control-message">')
                .prop('hidden', true).appendTo(host);
            announcement = $('<div class="km-sr-only" role="status" aria-live="polite" aria-atomic="true">')
                .appendTo(host);
            createPager('before');
            createPager('after');
        }

        function applyView() {
            grid.toggleClass('km-compact', compact);
            modes.find('button').each(function () {
                var active = ($(this).attr('data-view') === 'list') === compact;

                $(this).attr('aria-pressed', active ? 'true' : 'false');
            });
        }

        function announce(text) {
            window.clearTimeout(announcementTimer);
            announcement.empty();
            announcementTimer = window.setTimeout(function () {
                announcement.text(text);
            }, 30);
        }

        function move(item, direction) {
            var slot = Number(item.to) + direction;

            if (!currentBoard || slot < 1 || slot > currentBoard.products.length ||
                root.attr('aria-busy') === 'true') {
                return;
            }
            pending = {id: item.id, direction: direction, slot: slot};
            pin(item.id, slot);
        }

        function addMoves(card, item) {
            var actions = $('<div class="km-move-controls" data-role="move-controls">')
                .attr('aria-label', $t('Move %1').replace('%1', item.sku))
                .attr('role', 'group').appendTo(card);

            function button(direction, label, accessibleLabel, boundary) {
                $('<button type="button">').attr({
                    'data-direction': direction,
                    'aria-label': accessibleLabel.replace('%1', item.sku),
                    'aria-disabled': boundary ? 'true' : 'false'
                }).text(label).on('click', function () {
                    move(item, direction);
                }).appendTo(actions);
            }

            button(-1, $t('Move up'), $t('Move up %1'), Number(item.to) <= 1);
            button(1, $t('Move down'), $t('Move down %1'), Number(item.to) >= currentBoard.products.length);
            card.on('keydown', function (event) {
                if (event.altKey && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
                    event.preventDefault();
                    move(item, event.key === 'ArrowUp' ? -1 : 1);
                }
            });
        }

        function render(board, selection, visible, paging) {
            initialize();
            currentBoard = board;
            if (pending && (!selection.pins || Number(selection.pins[pending.id]) !== pending.slot)) {
                pending = null;
            }
            message.empty().prop('hidden', true);
            applyView();
            updatePagers(paging, board.products.length);
            if (selection.restore) {
                return;
            }
            grid.children('.km-card').each(function (index) {
                if (visible[index]) {
                    addMoves($(this), visible[index]);
                }
            });
        }

        function conflict(slot, occupant) {
            initialize();
            pending = null;
            message.text(occupant ?
                $t('Slot %1 is pinned by %2 (%3). Unpin that product or choose another slot.')
                    .replace('%1', slot).replace('%2', occupant.name).replace('%3', occupant.sku) :
                $t('Slot %1 is pinned. Unpin that product or choose another slot.').replace('%1', slot)
            ).prop('hidden', false);
            announce(message.text());
        }

        function restoreFocus(id) {
            var card, direction, item;

            if (!pending || Number(pending.id) !== Number(id)) {
                return;
            }
            card = grid.children('.km-card').filter(function () {
                return Number($(this).attr('data-id')) === Number(id);
            });
            direction = pending.direction;
            item = currentBoard && currentBoard.products.filter(function (product) {
                return Number(product.id) === Number(id);
            })[0];
            if (card.length && item) {
                card.find('[data-direction]').filter(function () {
                    return Number($(this).attr('data-direction')) === direction;
                }).trigger('focus');
                announce($t('%1 moved to slot %2.').replace('%1', item.sku).replace('%2', item.to));
            }
            pending = null;
        }

        return {
            render: render,
            conflict: conflict,
            restoreFocus: restoreFocus
        };
    };
});
