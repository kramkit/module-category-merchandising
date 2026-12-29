define([
    'jquery',
    'mage/translate',
    'Magento_Ui/js/modal/confirm',
    './controls',
    './drafts',
    './review'
], function ($, $t, confirm, createControls, createDrafts, createReview) {
    'use strict';

    var statuses = {
            available: $t('Available'),
            website: $t('Outside this website'),
            disabled: $t('Disabled'),
            hidden: $t('Hidden from catalog'),
            unknown: $t('Stock unknown'),
            unsalable: $t('Not salable')
        },
        reasons = {
            pin: $t('Pinned'),
            pin_unavailable: $t('Pinned despite availability'),
            current: $t('Current order'),
            name: $t('Name'),
            newest: $t('Newest first'),
            units: $t('Net units sold'),
            revenue: $t('Net sales'),
            unavailable: $t('Moved behind available items'),
            restore: $t('Previous order')
        };

    return function (config, element) {
        var root = $(element), selection, board, busy = false, lockedControls,
            page = 1, pageSize = 24,
            controls = createControls(element, pin, changePage),
            drafts = createDrafts(field, draftRequest, reset, update),
            review = createReview(field, update);

        function field(role) {
            return root.find('[data-role="' + role + '"]');
        }

        function notice(role, text) {
            field(role).text(text).prop('hidden', !text);
        }

        function canWrite() {
            return board && board.changed && selection.category === Number(field('category').val()) &&
                selection.store === Number(field('store').val()) && drafts.ready() && review.ready();
        }

        function update() {
            field('publish').prop('disabled', busy || !canWrite());
            field('publish').text(selection && selection.restore ? $t('Restore order') :
                (drafts.publication() ? $t('Approve and publish') : $t('Publish order')));
        }

        function reset() {
            preview(baseline(), null, true);
        }

        function draftRequest(metadata) {
            request('draft', metadata.action === 'open' ? baseline() : selection, function (result) {
                board = result;
                selection = result.draft.settings;
                selection.pins = Object.assign({}, selection.pins);
                field('find').val('');
                page = 1;
                render();
                notice('notice', (metadata.action === 'open' ? $t('Opened draft #%1 · Version %2') :
                    $t('Saved draft #%1 · Version %2')).replace('%1', result.draft.id)
                    .replace('%2', result.draft.version));
            }, metadata);
        }

        function request(action, input, done, metadata, reuseListing) {
            var unlocked, data;

            if (busy) {
                return;
            }
            busy = true;
            root.attr('aria-busy', 'true');
            unlocked = root.find('button,input,select,textarea').not('.km-bulk *, .km-audits *, .km-operations *, .km-experiment *').filter(':enabled');
            unlocked.prop('disabled', true);
            data = {
                form_key: window.FORM_KEY,
                selection: JSON.stringify(input),
                revision: board ? board.revision : '',
                baseline: reuseListing && board ? board.baseline : '',
                reviewed: action === 'publish' && board.reviewRequired && review.ready() ? '1' : '0'
            };
            if (metadata) {
                data.draft = JSON.stringify(metadata);
            }
            notice('error', '');
            $.ajax({
                url: root.attr('data-' + action),
                type: 'POST',
                dataType: 'json',
                showLoader: true,
                data: data
            }).always(function () {
                busy = false;
                root.attr('aria-busy', 'false');
                unlocked.prop('disabled', false);
                field('publish').prop('disabled', !canWrite());
                field('strategy').add(field('available')).prop('disabled', !!(selection && selection.restore));
            }).done(function (result) {
                if (result && (action === 'publish' ? result.changeId : result.revision)) {
                    done(result);
                } else {
                    invalidate($t('Refresh the page and sign in again.'));
                }
            }).fail(function (xhr) {
                notice('error', xhr.responseJSON && xhr.responseJSON.message ||
                    $t('Check your connection and permissions, then reload the category.'));
                if (selection) {
                    field('strategy').val(selection.strategy);
                    field('available').prop('checked', selection.availableFirst);
                }
            });
        }

        function invalidate(message) {
            board = null;
            field('board').prop('hidden', true);
            notice('error', message);
        }

        function baseline() {
            return {
                category: Number(field('category').val()),
                store: Number(field('store').val()),
                strategy: 'current',
                availableFirst: false,
                pins: {},
                restore: false
            };
        }

        function preview(next, focusId, clearDraft) {
            request('preview', next, function (result) {
                if (clearDraft) {
                    drafts.clear();
                    field('find').val('');
                    page = 1;
                }
                selection = next;
                board = result;
                render(focusId);
                if (focusId) {
                    field('grid').find('[data-id="' + focusId + '"] input').trigger('focus');
                    controls.restoreFocus(focusId);
                }
            }, null, !clearDraft);
        }

        function pin(id, slot) {
            var next = $.extend(true, {}, selection);

            if (!Number.isInteger(slot) || slot < 1 || slot > board.products.length) {
                notice('error', $t('Enter a slot within this category.'));
                return;
            }
            if (Object.keys(next.pins).some(function (key) {
                return Number(key) !== id && next.pins[key] === slot;
            })) {
                controls.conflict(slot, board.products.find(function (item) {
                    return item.id !== id && selection.pins[item.id] === slot;
                }));
                return;
            }
            next.pins[id] = slot;
            preview(next, id);
        }

        function enableDrag(node, item) {
            var start, target;

            function slotAt(event) {
                var hit = document.elementFromPoint(event.clientX, event.clientY),
                    destination = hit && hit.closest('.km-card');

                return destination && element.contains(destination) && destination !== node[0] ?
                    destination : null;
            }

            function clearDrag() {
                node.removeClass('km-lift');
                $(target).removeClass('km-drop');
                start = null;
                target = null;
            }

            node.addClass('km-movable').on('pointerdown', function (event) {
                var pointer = event.originalEvent;

                if (busy || !pointer.isPrimary || pointer.button !== 0 || $(event.target).closest('form,button,input,select,[data-role="move-controls"]').length) {
                    return;
                }
                start = {x: pointer.clientX, y: pointer.clientY, id: pointer.pointerId};
                this.setPointerCapture(start.id);
            }).on('pointermove', function (event) {
                var pointer = event.originalEvent;

                if (!start || start.id !== pointer.pointerId ||
                    Math.hypot(pointer.clientX - start.x, pointer.clientY - start.y) < 6) {
                    return;
                }
                node.addClass('km-lift');
                $(target).removeClass('km-drop');
                target = slotAt(pointer);
                $(target).addClass('km-drop');
            }).on('pointerup', function (event) {
                var pointer = event.originalEvent, destination, slot;

                if (!start || start.id !== pointer.pointerId) {
                    return;
                }
                destination = slotAt(pointer);
                slot = destination && Number(destination.dataset.slot);
                clearDrag();
                if (slot) {
                    pin(item.id, slot);
                }
            }).on('lostpointercapture pointercancel', clearDrag);
        }

        function salesValue(value) {
            return (value / 10000).toLocaleString(undefined, {maximumFractionDigits: 4});
        }

        function card(item) {
            var pinned = !!selection.pins[item.id],
                node = $('<article class="km-card">').attr({
                    'data-id': item.id,
                    'data-slot': item.to
                }).toggleClass('km-pinned', pinned),
                rank = $('<div class="km-rank">').appendTo(node),
                image = $('<div class="km-image">').appendTo(node),
                actions, slot;

            $('<span>').text($t('Slot %1').replace('%1', item.to)).appendTo(rank);
            $('<span>').text(item.from === item.to ? reasons[item.reason] :
                $t('From %1').replace('%1', item.from)).appendTo(rank);
            if (item.image) {
                $('<img loading="lazy" draggable="false" alt="">').attr('src', item.image).appendTo(image);
            } else {
                image.text(Array.from(item.name).slice(0, 2).join('').toUpperCase());
            }
            $('<h3>').text(item.name).appendTo(node);
            $('<div class="km-detail">').text(item.sku).appendTo(node);
            $('<div>').text(statuses[item.status]).toggleClass('km-risk', !item.available).appendTo(node);
            if (board.period && item.sales) {
                $('<div class="km-sales-totals">').text(
                    $t('%1 net units · %2 %3 net sales · %4 refunded units')
                        .replace('%1', salesValue(item.sales.units))
                        .replace('%2', salesValue(item.sales.revenue))
                        .replace('%3', board.period.currency)
                        .replace('%4', salesValue(item.sales.refunds))
                ).appendTo(node);
            }
            if (item.from !== item.to) {
                $('<div class="km-detail">').text(reasons[item.reason]).appendTo(node);
            }
            $('<div class="km-detail">').text($t('Position %1 → %2')
                .replace('%1', item.position).replace('%2', item.target)).appendTo(node);
            if (selection.restore) {
                return node;
            }

            enableDrag(node, item);
            actions = $('<form class="km-actions">').appendTo(node).on('submit', function (event) {
                event.preventDefault();
                pin(item.id, Number(slot.val()));
            });
            slot = $('<input class="admin__control-text" type="number" required min="1">')
                .attr({'max': board.products.length, 'aria-label': $t('Slot for %1').replace('%1', item.sku)})
                .val(item.to).appendTo(actions);
            $('<button type="submit">').text(pinned ? $t('Move') : $t('Pin')).appendTo(actions);
            if (pinned) {
                $('<button type="button">').text($t('Unpin')).on('click', function () {
                    var next = $.extend(true, {}, selection);

                    delete next.pins[item.id];
                    preview(next, item.id);
                }).appendTo(actions);
            }
            return node;
        }

        function matches() {
            var term = (field('find').val() || '').trim().toLocaleLowerCase();

            return board.products.filter(function (item) {
                return (item.sku + ' ' + item.name).toLocaleLowerCase().includes(term);
            });
        }

        function changePage(nextPage) {
            if (!board || busy) {
                return;
            }
            page = nextPage;
            renderGrid();
        }

        function renderGrid(focusId) {
            var products = matches(), pages = Math.max(1, Math.ceil(products.length / pageSize)),
                index = focusId ? products.findIndex(function (item) {
                    return Number(item.id) === Number(focusId);
                }) : -1,
                start, visible, grid = field('grid').empty();

            if (index >= 0) {
                page = Math.floor(index / pageSize) + 1;
            }
            page = Math.max(1, Math.min(page, pages));
            start = (page - 1) * pageSize;
            visible = products.slice(start, start + pageSize);
            visible.forEach(function (item) {
                grid.append(card(item));
            });
            field('empty').prop('hidden', products.length !== 0);
            controls.render(board, selection, visible, {
                page: page,
                pages: pages,
                first: products.length ? start + 1 : 0,
                last: start + visible.length,
                total: products.length
            });
        }

        function filter() {
            page = 1;
            if (board) {
                renderGrid();
            }
        }

        function render(focusId) {
            var cautions = [], last = '';

            field('board').prop('hidden', false);
            field('sales-scope').prop('hidden', !board.period);
            field('sales-period').text(board.period ?
                $t('%1 to %2 UTC (end excluded) · %3 products with positive scores')
                    .replace('%1', board.period.from).replace('%2', board.period.until)
                    .replace('%3', board.period.positive) : '');
            field('title').text(board.name + ' · ' + board.store);
            field('summary').text($t('%1 products · %2 moved · %3 positions will change · %4 pinned')
                .replace('%1', board.products.length).replace('%2', board.moves)
                .replace('%3', board.changed).replace('%4', Object.keys(selection.pins).length));
            if (!board.active) {
                cautions.push($t('This category is inactive.'));
            }
            if (board.anchor) {
                cautions.push($t('Inherited products may appear between these items.'));
            }
            if (board.sort !== 'position') {
                cautions.push($t('The default sort for this store is %1.').replace('%1', board.sort));
            }
            if (board.warnings) {
                cautions.push($t('Unavailable products pinned here – %1.').replace('%1', board.warnings));
            }
            if (selection.restore) {
                cautions.push($t('You are previewing the order before the last publication.'));
            }
            field('caution').text(cautions.join(' '));
            if (board.lastId) {
                last = (board.restored ? $t('Restored') : $t('Published')) + ' · ' +
                    $t('Change #%1 by admin #%2').replace('%1', board.lastId).replace('%2', board.lastAdmin) +
                    ' · ' + board.lastDate + ' UTC';
            }
            if (board.publishedDraft) {
                last += ' · ' + $t('Approved draft #%1 · Version %2').replace('%1', board.publishedDraft)
                    .replace('%2', board.publishedVersion);
            }
            if (board.campaignId) {
                last += ' · ' + $t('Campaign #%1').replace('%1', board.campaignId);
            }
            if (board.bulkId) {
                last += ' · ' + $t('Bulk job #%1').replace('%1', board.bulkId);
            }
            if (board.ruleVersion) {
                last += ' · ' + $t('Rule revision %1').replace('%1', board.ruleVersion);
            }
            field('latest').text(last);
            field('restore').prop('hidden', !board.canRestore || selection.restore);
            field('hint').prop('hidden', selection.restore);
            field('strategy').val(selection.strategy).prop('disabled', selection.restore);
            field('available').prop('checked', selection.availableFirst).prop('disabled', selection.restore);
            renderGrid(focusId);
            drafts.render(board, selection.restore);
            review.render(board);
            root.trigger('merch:loaded', [$.extend({}, board, {
                categoryId: selection.category, restore: selection.restore, settings: $.extend(true, {}, selection)
            })]);
        }

        function publish() {
            if (!canWrite() || busy) {
                return;
            }
            request('publish', selection, function (response) {
                var message = $t('Saved change #%1.').replace('%1', response.changeId);

                if (response.refresh === 'failed') {
                    message += ' ' + $t('Refresh failed. Reindex category products and search, then refresh page caches.');
                } else if (response.refresh === 'invalid') {
                    message += ' ' + $t('An index is still out of date. Check category and search indexing before relying on the listing.');
                } else if (response.refresh === 'scheduled') {
                    message += ' ' + $t('Scheduled indexers must finish before the storefront is current.');
                }
                notice('notice', message);
                field('find').val('');
                invalidate('');
                reset();
            }, drafts.publication());
        }

        root.on('merch:busy', function (event, locked) {
            busy = locked;
            root.attr('aria-busy', String(locked));
            if (locked) {
                lockedControls = root.find('button,input,select,textarea').not('.km-rules *, .km-campaigns *, .km-bulk *, .km-audits *, .km-operations *, .km-experiment *').filter(':enabled');
                lockedControls.prop('disabled', true);
            } else if (lockedControls) {
                lockedControls.prop('disabled', false);
                update();
            }
        }).on('merch:changed', function () {
            invalidate('');
            reset();
        });

        // Queue links only prefill the selectors. A new tab never requests a publication.
        function applyQueueScope() {
            var params = new URLSearchParams(window.location.search),
                category = params.get('merch_category'),
                store = params.get('merch_store');

            if (/^[1-9][0-9]{0,9}$/.test(category) && /^[1-9][0-9]{0,9}$/.test(store) &&
                field('store').find('option').filter(function () { return this.value === store; }).length) {
                field('store').val(store).trigger('change');
                field('category').val(category).trigger('change');
            }
        }

        applyQueueScope();
        field('open').on('submit', function (event) {
            event.preventDefault();
            notice('notice', '');
            reset();
        });
        field('category').add(field('store')).on('input change', function () {
            invalidate('');
            notice('notice', '');
        });
        field('strategy').add(field('available')).on('change', function () {
            preview($.extend({}, selection, {
                strategy: field('strategy').val(),
                availableFirst: field('available').is(':checked')
            }));
        });
        field('refresh-listing').on('click', function () {
            request('preview', selection, function (result) {
                board = result;
                render();
            });
        });
        field('find').on('input', filter);
        field('reset').on('click', reset);
        field('restore').on('click', function () {
            preview($.extend(baseline(), {restore: true}), null, true);
        });
        field('publish').on('click', function () {
            if (canWrite()) {
                confirm({
                    title: selection.restore ? $t('Restore previous order?') : $t('Publish this order?'),
                    content: $t('This will update %1 position values across all store views. Category membership stays the same.')
                        .replace('%1', board.changed),
                    actions: {confirm: publish}
                });
            }
        });
    };
});
