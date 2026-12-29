define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var issues = {
            inherited: $t('Child categories contribute products. Their positions stay under the child category.'),
            sort: $t('The default sort overrides category positions. The default listing will keep its current order.'),
            ties: $t('Some positions tie. The projection keeps the current order within each tie.'),
            stale: $t('The category or search index may be stale. Check indexing before relying on these results.'),
            pin: $t('A pinned product is unavailable or absent from this view.'),
            variants: $t('Some configurable options are unavailable.'),
            variantLimit: $t('Variant checks stopped at 2,000 links. Review the remaining options separately.'),
            missing: $t('An eligible assignment is missing from the native listing. Check filters, prices and indexing.'),
            limited: $t('More than 500 listing results. A complete projection is unavailable.'),
            inactive: $t('This category is inactive or displays only a static block.'),
            provider: $t('Another provider may control this listing. These native results cannot confirm its order.'),
            unverified: $t('The native listing could not be loaded. Check search availability and the application log.')
        },
        exclusions = {
            missing: $t('Missing from native results'),
            hidden: $t('Hidden from catalog'),
            website: $t('Outside this website'),
            disabled: $t('Disabled'),
            unsalable: $t('Not salable'),
            unknown: $t('Stock unknown')
        };

    function table(view) {
        var result = $('<table class="km-pair">'), head = $('<tr>'), body = $('<tbody>'),
            length = Math.max(view.current.length, view.projected.length), i;

        [$t('Rank'), $t('Current listing'), $t('Projected listing')].forEach(function (text) {
            head.append($('<th scope="col">').text(text));
        });
        result.append($('<thead>').append(head), body);
        for (i = 0; i < length; i++) {
            body.append($('<tr>').append(
                $('<th scope="row">').text(i + 1),
                product(view.current[i], false, i),
                product(view.projected[i], true, i)
            ));
        }
        return result;
    }

    function product(item, projected, index) {
        var cell = $('<td>');

        if (!item) {
            return cell.text('—');
        }
        $('<strong>').text(item.name).appendTo(cell);
        $('<small>').text(item.sku).appendTo(cell);
        if (item.inherited) {
            $('<span class="km-badge">').text($t('Inherited')).appendTo(cell);
        }
        if (projected && item.rank !== index + 1) {
            cell.addClass('km-moved');
            $('<span class="km-badge">').text($t('From %1').replace('%1', item.rank)).appendTo(cell);
        }
        return cell;
    }

    return function (field, update) {
        var selected, acknowledged = {}, current;

        function ready() {
            return current && current.views.every(function (view) {
                return !view.issues.length || acknowledged[view.storeId];
            });
        }

        function status() {
            var waiting = current.views.filter(function (view) {
                return view.issues.length && !acknowledged[view.storeId];
            });

            field('review-status').text(waiting.length ?
                $t('Review before publishing · %1').replace('%1', waiting.map(function (v) {
                    return v.store;
                }).join(', ')) : $t('All affected views checked.'));
            field('views').children().each(function (i) {
                var view = current.views[i];

                $(this).attr('aria-pressed', view.storeId === selected ? 'true' : 'false')
                    .text(view.store + (view.issues.length && !acknowledged[view.storeId] ?
                        ' · ' + view.issues.length : ' ✓'));
            });
            update();
        }

        function display(view) {
            var panel = field('comparison').empty(), details, warnings, check;

            selected = view.storeId;
            $('<p class="km-context">').text([view.website, $t('Stock #%1').replace('%1', view.stockId),
                $t('Default sort · %1').replace('%1', view.sort)].join('   /   ')).appendTo(panel);
            if (view.issues.length) {
                warnings = $('<ul class="km-warnings">').appendTo(panel);
                view.issues.forEach(function (code) {
                    $('<li>').text(issues[code]).appendTo(warnings);
                });
            }
            if (view.leaving.length) {
                $('<p class="km-risk">').text($t('Leaving the first 12 · %1')
                    .replace('%1', view.leaving.join(', '))).appendTo(panel);
            }
            if (view.absent.length || view.options.length) {
                details = $('<details>').appendTo(panel);
                $('<summary>').text($t('Excluded assignments and unavailable options (%1)')
                    .replace('%1', view.absent.length + view.options.length)).appendTo(details);
                view.absent.forEach(function (row) {
                    $('<div>').text(row.sku + ' · ' + exclusions[row.reason] +
                        (row.pinned ? ' · ' + $t('Pinned') : '')).appendTo(details);
                });
                view.options.forEach(function (row) {
                    $('<div>').text(row.sku + ' · ' + row.children.join(', ')).appendTo(details);
                });
            }
            if (view.current.length) {
                $('<div class="km-table-scroll">').append(table(view)).appendTo(panel);
            } else if (!view.issues.includes('unverified')) {
                $('<p>').text($t('No products in the native listing.')).appendTo(panel);
            }
            if (view.issues.length) {
                check = $('<input type="checkbox">').prop('checked', !!acknowledged[selected]);
                $('<label class="km-check km-confirm">').append(check,
                    document.createTextNode($t('I reviewed the warnings for %1.').replace('%1', view.store)))
                    .appendTo(panel);
                check.on('change', function () {
                    acknowledged[view.storeId] = this.checked;
                    status();
                });
            }
            status();
        }

        function render(board) {
            var host = field('views').empty();

            current = board;
            field('listing-age').text(board.reusedListing ?
                $t('Using recent listing results. Saving and publishing check again.') : '');
            acknowledged = {};
            board.views.forEach(function (view) {
                $('<button type="button">').on('click', function () {
                    display(view);
                }).appendTo(host);
            });
            display(board.views.find(function (view) {
                return view.storeId === board.storeId;
            }) || board.views[0]);
        }

        return {render: render, ready: ready};
    };
});
