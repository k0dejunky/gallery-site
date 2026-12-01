<?php $title = 'Funnel'; ?>

<?php
/* Formatting helpers shared by every block below. A rate arrives as null when
   the denominator was zero, which is not the same as zero per cent. */
$fmt = static fn (int $n): string => number_format($n);
$pct = static fn (?float $v): string => $v === null ? '&mdash;' : number_format($v, 1) . '%';

$delta = static function (int $now, int $before): array {
    if ($before <= 0) {
        return $now > 0
            ? ['new', 'up']
            : ['&mdash;', 'flat'];
    }
    $change = (($now - $before) / $before) * 100;
    if (abs($change) < 0.5) {
        return ['flat', 'flat'];
    }
    return [
        ($change > 0 ? '+' : '') . number_format($change, 0) . '%',
        $change > 0 ? 'up' : 'down',
    ];
};

$clip = static function (string $s, int $max = 46): string {
    $s = trim($s);
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
};

$maxDaily = 1;
foreach ($daily as $dayRow) {
    $maxDaily = max($maxDaily, (int) $dayRow['total']);
}

$kpis = [
    [
        'label' => 'Searches',
        'value' => $fmt((int) $week['search']),
        'note'  => 'vs ' . $fmt((int) $prev['search']) . ' the week before',
        'delta' => $delta((int) $week['search'], (int) $prev['search']),
    ],
    [
        'label' => 'Search found something',
        'value' => $pct($rates['search_success']),
        'note'  => $fmt((int) $week['search'] - (int) $week['search_empty']) . ' of ' . $fmt((int) $week['search']) . ' searches',
    ],
    [
        'label' => 'Paywall &rarr; upgrade',
        'value' => $pct($rates['paywall_click']),
        'note'  => $fmt((int) $week['upgrade_click']) . ' clicks from ' . $fmt((int) $week['paywall_seen']) . ' walls',
    ],
    [
        'label' => 'Videos finished',
        'value' => $pct($rates['video_finish']),
        'note'  => $fmt((int) $week['video_finish']) . ' of ' . $fmt((int) $week['video_start']) . ' starts',
    ],
    [
        'label' => 'Chat answered',
        'value' => $pct($rates['chat_reply']),
        'note'  => $fmt((int) $week['chat_reply']) . ' operator replies / ' . $fmt((int) $week['chat_send']) . ' messages',
    ],
];
?>

<p class="muted">
    What people do, not how many pages were served. The cards and most tables use a seven day window;
    the events table also carries thirty days, and the activity chart covers the last fourteen.
    Counting starts from the moment each event was added &mdash; older traffic has no events.
</p>

<p class="funnel-actions">
    <a class="btn btn-sm btn-outline" href="<?= e(url('/admin')) ?>">&larr; Dashboard</a>
    <a class="btn btn-sm btn-outline" href="<?= e(url('/admin/traffic')) ?>">Traffic analytics</a>
    <a class="btn btn-sm btn-outline" href="<?= e(url('/admin/chat')) ?>?queue=unread">Chat queue</a>
</p>

<section class="adm-section">
    <div class="adm-section-head"><h2>Last 7 days</h2></div>

    <div class="stat-cards">
        <?php foreach ($kpis as $kpi): ?>
            <div class="stat-card kpi">
                <b><?= $kpi['value'] ?></b>
                <small><?= $kpi['label'] ?></small>
                <p class="funnel-note">
                    <?= $kpi['note'] ?>
                    <?php if (isset($kpi['delta'])): ?>
                        <span class="funnel-delta <?= $kpi['delta'][1] ?>"><?= $kpi['delta'][0] ?></span>
                    <?php endif; ?>
                </p>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="funnel-split">
        <div class="sys-card">
            <h2>Events</h2>
            <div class="users-table-wrap funnel-scroll">
                <?php // The floor makes the wrapper scroll on a phone instead of
                      // squeezing the label column to four characters per line.
                      // The .funnel-split grid gives this card enough room for it. ?>
                <table class="funnel-table wide">
                    <thead>
                        <tr>
                            <th>What</th>
                            <th class="num">7 days</th>
                            <th class="num">30 days</th>
                            <th class="num">Guests</th>
                            <th class="num">Members</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($labels as $name => $label): ?>
                            <tr>
                                <td><?= e($label) ?></td>
                                <td class="num"><?= $fmt((int) ($week[$name] ?? 0)) ?></td>
                                <td class="num"><?= $fmt((int) ($month[$name] ?? 0)) ?></td>
                                <td class="num"><?= $fmt((int) ($audience[$name]['guests'] ?? 0)) ?></td>
                                <td class="num"><?= $fmt((int) ($audience[$name]['members'] ?? 0)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted funnel-hint">
                Guests are visitors with no account &mdash; the only audience a paywall can convert.
            </p>
        </div>

        <div class="sys-card">
            <h2>Rates</h2>
            <table class="funnel-table">
                <thead>
                    <tr>
                        <th>Conversion</th>
                        <th class="num">7 days</th>
                        <th class="num">30 days</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $rateRows = [
                        ['Searches with no result', 'search_empty'],
                        ['Searches that found something', 'search_success'],
                        ['Paywall &rarr; upgrade click', 'paywall_click'],
                        ['Video start &rarr; finish', 'video_finish'],
                        ['Chat message &rarr; operator reply', 'chat_reply'],
                    ];
                    ?>
                    <?php foreach ($rateRows as [$label, $key]): ?>
                        <tr>
                            <td><?= $label ?></td>
                            <td class="num"><?= $pct($rates[$key]) ?></td>
                            <td class="num"><?= $pct($ratesMonth[$key]) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="muted funnel-hint">
                A dash means the denominator was zero in that window &mdash; not zero per cent.
            </p>
        </div>
    </div>
</section>

<section class="adm-section">
    <div class="adm-section-head">
        <h2>Daily activity</h2>
        <p>Last 14 days, by stage. The bar is relative to the busiest day.</p>
    </div>

    <div class="sys-card">
        <div class="users-table-wrap funnel-scroll">
            <table class="funnel-table wide">
                <thead>
                    <tr>
                        <th>Day</th>
                        <th class="num">Search</th>
                        <th class="num">Paywall</th>
                        <th class="num">Video</th>
                        <th class="num">Chat</th>
                        <th class="num">Total</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($daily as $dayRow): ?>
                        <?php $by = $dayRow['by']; ?>
                        <tr>
                            <td class="funnel-day"><?= e($dayRow['label']) ?></td>
                            <td class="num"><?= $fmt((int) $by['search']) ?></td>
                            <td class="num"><?= $fmt((int) $by['paywall_seen']) ?></td>
                            <td class="num"><?= $fmt((int) $by['video_start']) ?></td>
                            <td class="num"><?= $fmt((int) $by['chat_send']) ?></td>
                            <td class="num">
                                <?= $fmt((int) $dayRow['total']) ?>
                                <progress class="funnel-progress" max="<?= (int) $maxDaily ?>" value="<?= (int) $dayRow['total'] ?>"></progress>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="adm-section">
    <div class="adm-section-head">
        <h2>What people look for</h2>
        <p>Top terms in the last 7 days, and the ones that returned nothing.</p>
    </div>

    <div class="stats-grid">
        <div class="sys-card">
            <h2>Most searched</h2>
            <?php if ($topSearches === []): ?>
                <p class="muted funnel-empty">No searches recorded in this window.</p>
            <?php else: ?>
                <table class="funnel-list">
                    <tbody>
                        <?php foreach ($topSearches as $row): ?>
                            <tr>
                                <td>
                                    <?php if ($row['meta'] === ''): ?>
                                        <span class="muted">(empty)</span>
                                    <?php else: ?>
                                        <?= e($clip($row['meta'])) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= $fmt($row['n']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="sys-card">
            <h2>Found nothing</h2>
            <?php if ($topEmpty === []): ?>
                <p class="muted funnel-empty">Every search in this window found something.</p>
            <?php else: ?>
                <table class="funnel-list">
                    <tbody>
                        <?php foreach ($topEmpty as $row): ?>
                            <tr>
                                <td>
                                    <?php if ($row['meta'] === ''): ?>
                                        <span class="muted">(empty)</span>
                                    <?php else: ?>
                                        <?= e($clip($row['meta'])) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= $fmt($row['n']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="adm-section">
    <div class="adm-section-head">
        <h2>The paywall</h2>
        <p>Where the wall is shown, which tier it asks for, and which tier the click asks for.</p>
    </div>

    <div class="funnel-trio">
        <div class="sys-card">
            <h2>Where the wall is seen</h2>
            <?php if ((int) $paywall['total'] === 0): ?>
                <p class="muted funnel-empty">No paywall impressions in this window.</p>
            <?php else: ?>
                <table class="funnel-list">
                    <tbody>
                        <?php foreach (['gallery' => 'Galleries', 'image' => 'Images', 'video' => 'Videos'] as $mediaKey => $mediaLabel): ?>
                            <tr>
                                <td><?= $mediaLabel ?></td>
                                <td class="num"><?= $fmt((int) $paywall['types'][$mediaKey]) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="muted funnel-hint"><?= $fmt((int) $paywall['total']) ?> walls shown in the last 7 days.</p>
            <?php endif; ?>
        </div>

        <div class="sys-card">
            <h2>Walls by tier</h2>
            <?php if ($paywallTiers === [] && (int) $paywall['untiered'] === 0): ?>
                <p class="muted funnel-empty">No paywall impressions in this window.</p>
            <?php else: ?>
                <table class="funnel-list">
                    <tbody>
                        <?php foreach ($paywallTiers as $row): ?>
                            <tr>
                                <td>
                                    <?= e($row['label']) ?>
                                    <span class="muted">(level <?= (int) $row['level'] ?>)</span>
                                </td>
                                <td class="num"><?= $fmt($row['n']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ((int) $paywall['untiered'] > 0): ?>
                            <tr>
                                <td><span class="muted">Tier not recorded</span></td>
                                <td class="num"><?= $fmt((int) $paywall['untiered']) ?></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                <?php if ((int) $paywall['untiered'] > 0): ?>
                    <p class="muted funnel-hint">
                        The tier is recorded from this build onward; impressions from before it only carry the media type.
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="sys-card">
            <h2>Upgrade clicks by tier</h2>
            <?php if ($tierSplit === []): ?>
                <p class="muted funnel-empty">No upgrade clicks in this window.</p>
            <?php else: ?>
                <table class="funnel-list">
                    <tbody>
                        <?php foreach ($tierSplit as $row): ?>
                            <tr>
                                <td>
                                    <?php if ($row['level'] === null): ?>
                                        <span class="muted"><?= e($row['label']) ?></span>
                                    <?php else: ?>
                                        <?= e($row['label']) ?>
                                        <span class="muted">(level <?= (int) $row['level'] ?>)</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= $fmt($row['n']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="adm-section">
    <div class="adm-section-head">
        <h2>Video engagement</h2>
        <p>The sets people start most, and how many of those starts were watched to the end.</p>
    </div>

    <div class="sys-card">
        <?php if ($topVideos === []): ?>
            <p class="muted funnel-empty">No videos started in this window.</p>
        <?php else: ?>
            <div class="users-table-wrap funnel-scroll">
                <table class="funnel-table wide">
                    <thead>
                        <tr>
                            <th>Video</th>
                            <th class="num">Starts</th>
                            <th class="num">Finished</th>
                            <th class="num">Finish rate</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($topVideos as $video): ?>
                            <tr>
                                <td>
                                    <a href="<?= e(url('/videos/' . (int) $video['id'])) ?>" target="_blank" rel="noopener">
                                        <?= e($clip($video['label'])) ?>
                                    </a>
                                </td>
                                <td class="num"><?= $fmt($video['started']) ?></td>
                                <td class="num"><?= $fmt($video['finished']) ?></td>
                                <td class="num"><?= $video['started'] > 0 ? $pct(round($video['finished'] / $video['started'] * 100, 1)) : '&mdash;' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="adm-section">
    <div class="adm-section-head"><h2>How to read it</h2></div>

    <div class="sys-card">
        <ul class="muted funnel-legend">
            <li><b>Searches that found nothing</b> is the clearest signal that the catalogue is missing a word
                people use, or that the search is too strict. Compare it with the missed searches on
                <a href="<?= e(url('/admin/traffic')) ?>">Traffic</a> before adding a category.</li>
            <li><b>Guests versus members</b> matters because a member who can already see the set never meets the
                wall. A high guest count with a low click rate is a pricing or wording problem, not a traffic one.</li>
            <li><b>Paywall &rarr; upgrade click</b> is the offer, not the payment. Impressions count every wall
                &mdash; the gallery page, the image page and the video player &mdash; so the rate is per visit, not
                per page. A wall that is seen a lot and clicked rarely is describing the wrong thing (a tier,
                not a set).</li>
            <li><b>Walls by tier</b> shows what the offer is actually selling: a stack of Platinum walls with
                almost no clicks says that tier is wrong for that traffic, while an even spread means the
                content mix is the problem, not the price.</li>
            <li><b>Video start &rarr; finish</b> is the player's health: a low rate on a long video is normal,
                a low rate on a short one means the stream is stalling. The per-video table shows which ones.</li>
            <li><b>Chat answered</b> is the operator's turn-around. A growing gap between messages and replies is a
                queue problem &mdash; the queue is on <a href="<?= e(url('/admin/chat')) ?>?queue=unread">Chat</a>.</li>
        </ul>
        <p class="muted funnel-foot">
            <?php if ($freshness['at'] !== null): ?>
                Last event received
                <b><?= e(date('j M Y H:i', (int) strtotime((string) $freshness['at']))) ?></b>
                (<?= e(time_ago((int) $freshness['age'])) ?>).
            <?php else: ?>
                No events recorded yet.
            <?php endif; ?>
            <b><?= $fmt((int) $totalAll) ?></b> events stored all time.
        </p>
    </div>
</section>
