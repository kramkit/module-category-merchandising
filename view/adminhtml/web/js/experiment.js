define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    var counts = ['exposed', 'clickers', 'cart_users', 'buyers', 'returned_buyers'],
        metrics = {
            buyers: $t('Purchase rate among exposed shoppers'),
            clickers: $t('Product click rate among exposed shoppers'),
            cart_users: $t('Add-to-cart rate among exposed shoppers'),
            returned_buyers: $t('Return rate among exposed shoppers'),
            buyer_returns: $t('Return rate among buyers')
        },
        outcomes = {
            descriptive: [$t('Observed differences'), $t('The comparison groups can differ for reasons besides merchandising.')],
            stop_review: [
                $t('Pause and review the experiment'), $t('The return-rate interval exceeds your acceptable increase.')
            ],
            sample_imbalance: [
                $t('Inconclusive — sample imbalance'), $t('Review assignment and exposure counting before drawing a conclusion.')
            ],
            target_out_of_range: [
                $t('Inconclusive — sample target exceeds the calculator limit'),
                $t('This design requires more than 1,000,000,000 exposures per group.')
            ],
            below_target: [
                $t('Inconclusive — below the planned sample'), $t('The purchase comparison needs at least %1 exposures per group.')
            ],
            window_open: [
                $t('Inconclusive — review window open'), $t('Review again after the planned decision date and return follow-up.')
            ],
            inconclusive: [
                $t('Inconclusive — purchase interval includes zero'),
                $t('The data remain compatible with no change in purchase rate.')
            ],
            guardrail_uncertain: [
                $t('Higher purchase rate with unresolved return risk'),
                $t('The return interval still allows an increase above your acceptable limit.')
            ],
            lower_conversion: [
                $t('Lower purchase rate in treatment'), $t('The purchase-rate interval is below zero.')
            ],
            higher_conversion: [
                $t('Higher purchase rate with return guardrail met'), $t('The purchase-rate interval is above zero.')
            ]
        },
        balanceLabels = {
            too_small: $t('The 50/50 balance check needs at least 10 total exposures.'),
            imbalanced: $t('Exposure counts differ from the expected 50/50 split (p < 0.01).'),
            within_expectation: $t('The 50/50 balance check found no mismatch at p < 0.01.')
        },
        guardrailLabels = {
            unavailable: $t('Return guardrail unavailable until both groups have exposures.'),
            breach: $t('Return guardrail crossed. The entire interval is above %1 pp.'),
            clear: $t('Return guardrail met. The interval stays at or below %1 pp.'),
            uncertain: $t('Return guardrail unresolved. The interval includes increases above %1 pp.')
        },
        locale = document.documentElement.lang.replace(/_/g, '-') || undefined,
        numberFormat = new Intl.NumberFormat(locale, {maximumFractionDigits: 6});

    function format(phrase, values) {
        return phrase.replace(/%([1-9])/g, function (token, index) {
            return index <= values.length ? String(values[index - 1]) : token;
        });
    }

    function points(value) {
        return numberFormat.format(value * 100);
    }

    function rateCell(row, result, group) {
        var rate = result[group + '_rate'],
            cell = $('<td>').appendTo(row);

        if (rate !== null) {
            $('<strong>').text(format($t('%1%'), [points(rate)])).appendTo(cell);
        }
        $('<small>').text(format($t('%1 of %2'), [numberFormat.format(result[group + '_count']),
            numberFormat.format(result[group + '_size'])])).appendTo(cell);
    }

    function group(form, groupName) {
        var totals = {};

        counts.forEach(function (key) {
            totals[key] = form.elements[groupName + '_' + key].valueAsNumber;
        });
        return totals;
    }

    function planningInputs(form) {
        return {baseline: form.elements.baseline.valueAsNumber, mde: form.elements.mde.valueAsNumber};
    }

    function download(result) {
        var plan = result.plan || {},
            rows = [[
                'comparison', 'outcome', 'review_complete', 'baseline_purchase_percent', 'detectable_lift_pp',
                'target_per_group', 'return_limit_pp', 'control_exposed', 'treatment_exposed', 'balance', 'guardrail',
                'metric', 'control_count', 'control_denominator', 'treatment_count', 'treatment_denominator',
                'control_percent', 'treatment_percent', 'difference_pp', 'lower_95_pp', 'upper_95_pp'
            ]], url, link;

        Object.keys(metrics).forEach(function (key) {
            var item = result.metrics[key];

            rows.push([
                result.comparison, result.status, result.review_complete, plan.baseline, plan.mde,
                plan.sample_per_arm, result.return_limit, result.control_exposed, result.treatment_exposed,
                result.balance, result.guardrail, key, item.control_count, item.control_size,
                item.treatment_count, item.treatment_size, item.control_rate === null ? null : item.control_rate * 100,
                item.treatment_rate === null ? null : item.treatment_rate * 100,
                item.difference === null ? null : item.difference * 100, item.lower === null ? null : item.lower * 100,
                item.upper === null ? null : item.upper * 100
            ]);
        });
        url = window.URL.createObjectURL(new Blob([rows.map(function (row) {
            return row.join(',');
        }).join('\r\n') + '\r\n'], {type: 'text/csv;charset=utf-8'}));
        link = $('<a>').attr({href: url, download: 'category-merchandising-experiment.csv'}).appendTo(document.body);
        link[0].click();
        link.remove();
        window.setTimeout(function () {
            window.URL.revokeObjectURL(url);
        }, 1000);
    }

    return function (config, element) {
        var root = $(element),
            fields = Object.create(null),
            planning, analysis, result;

        root.find('[data-ke]').each(function () {
            fields[this.getAttribute('data-ke')] = $(this);
        });

        function formState(name) {
            return {
                form: fields[name + '-form'],
                button: fields[name + '-button'],
                message: fields[name + '-message'],
                error: fields[name + '-error'],
                pending: null
            };
        }

        function clear(state) {
            var request = state.pending;

            state.pending = null;
            state.button.prop('disabled', false);
            state.message.empty();
            state.error.empty().prop('hidden', true);
            if (request) {
                request.abort();
            }
            if (state === analysis) {
                result = null;
                fields.results.prop('hidden', true);
                fields.rows.empty();
            }
        }

        function request(state, payload, done) {
            var pending;

            function showError(message) {
                state.message.empty();
                state.error.text(message || $t('The calculation failed. Refresh the page if your Admin session has expired.'))
                    .prop('hidden', false);
            }

            clear(state);
            state.button.prop('disabled', true);
            state.message.text($t('Calculating…'));
            pending = $.ajax({
                url: root.attr('data-url'),
                type: 'POST',
                dataType: 'json',
                data: {form_key: window.FORM_KEY, payload: JSON.stringify(payload)}
            });
            state.pending = pending;
            pending.done(function (response) {
                if (state.pending !== pending) {
                    return;
                }
                if (response && (payload.action === 'plan' ? response.plan : response.metrics && outcomes[response.status])) {
                    state.message.empty();
                    done(response);
                } else {
                    showError(response && response.message);
                }
            }).fail(function (xhr) {
                if (state.pending === pending) {
                    showError(xhr.responseJSON && xhr.responseJSON.message);
                }
            }).always(function () {
                if (state.pending === pending) {
                    state.pending = null;
                    state.button.prop('disabled', false);
                }
            });
        }

        function render(response) {
            var text = outcomes[response.status],
                randomized = response.comparison === 'randomized';

            result = response;
            fields.outcome.text(text[0]);
            fields['outcome-detail'].text(format(text[1], [response.plan &&
                numberFormat.format(response.plan.sample_per_arm)]));
            fields.exposures.text(format($t('%1 control exposures · %2 treatment exposures'), [
                numberFormat.format(response.control_exposed), numberFormat.format(response.treatment_exposed)
            ]));
            fields.diagnostics.prop('hidden', !randomized);
            fields.method.prop('hidden', !randomized);
            fields['interval-header'].prop('hidden', !randomized);
            if (randomized) {
                fields.balance.text(balanceLabels[response.balance]);
                fields.guardrail.text(format(guardrailLabels[response.guardrail], [
                    numberFormat.format(response.return_limit)
                ]));
            }
            Object.keys(metrics).forEach(function (key) {
                var row = $('<tr>').appendTo(fields.rows),
                    item = response.metrics[key];

                $('<th scope="row">').text(metrics[key]).appendTo(row);
                rateCell(row, item, 'control');
                rateCell(row, item, 'treatment');
                $('<td>').text(item.difference === null ? '—' : points(item.difference)).appendTo(row);
                if (randomized) {
                    $('<td>').text(item.lower === null ? '—' : format($t('%1 to %2'), [
                        points(item.lower), points(item.upper)
                    ])).appendTo(row);
                }
            });
            fields.results.attr('data-outcome', response.status).prop('hidden', false);
            analysis.message.text(text[0]);
        }

        function updateDesign() {
            var randomized = analysis.form[0].elements.comparison.value === 'randomized';

            fields.holdout.prop({hidden: !randomized, disabled: !randomized});
        }

        planning = formState('plan');
        analysis = formState('analysis');
        updateDesign();
        planning.button.prop('disabled', false);
        analysis.button.prop('disabled', false);

        planning.form.on('input change', function () {
            clear(planning);
            if (analysis.form[0].elements.comparison.value === 'randomized') {
                clear(analysis);
            }
        }).on('submit', function (event) {
            event.preventDefault();
            request(planning, $.extend({action: 'plan'}, planningInputs(this)), function (response) {
                var target = response.plan.sample_per_arm;

                planning.message.text(target === null ? $t('Target exceeds 1,000,000,000 exposures per group.') :
                    format($t('Estimated target is %1 exposures per group.'), [numberFormat.format(target)]));
            });
        });

        analysis.form.on('input change', function () {
            updateDesign();
            clear(analysis);
        }).on('submit', function (event) {
            var payload = {
                action: 'analyze',
                comparison: this.elements.comparison.value,
                control: group(this, 'control'),
                treatment: group(this, 'treatment')
            };

            event.preventDefault();
            if (payload.comparison === 'randomized') {
                if (!planning.form[0].reportValidity()) {
                    return;
                }
                $.extend(payload, planningInputs(planning.form[0]), {
                    return_limit: this.elements.return_limit.valueAsNumber,
                    review_complete: this.elements.review_complete.checked
                });
            }
            request(analysis, payload, render);
        });

        fields.export.on('click', function () {
            if (result) {
                download(result);
            }
        });
    };
});
