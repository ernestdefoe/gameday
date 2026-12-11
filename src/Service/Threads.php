<?php

namespace ErnestDefoe\Gameday\Service;

use Carbon\Carbon;
use ErnestDefoe\Gameday\GamedayThread;
use ErnestDefoe\Gameday\Service\Sports\Sports;
use ErnestDefoe\Gameday\TeamTag;
use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\Config;
use Flarum\Post\CommentPost;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;
use Resofire\Picks\PickEvent;

/**
 * Opening, starting and finishing a game's thread.
 *
 * 🚨 A game thread is an ORDINARY DISCUSSION. Not a content type, not a row
 * with a flag nothing else understands — so it is quotable, searchable,
 * moderatable, and still there if this extension is removed. That is the test
 * of whether a feature owns its content or merely borrows it.
 *
 * 🚨 Every pass is idempotent, because the schedule may overlap itself and a
 * site whose cron was off for a day catches up on the next tick rather than
 * skipping what it missed. `gameday_threads.event_id` is unique, which is what
 * actually enforces that rather than a check-then-insert.
 */
class Threads
{
    /**
     * The closing lines of every opening post this extension has generated.
     *
     * 🚨 Matched on the CLOSING line rather than on "kicks off". A member
     * opening their own thread may well write "kicks off in an hour"; nobody
     * writes these sentences. Each has been the last line of every generated
     * opener of its era, which makes it a signature rather than a guess about
     * wording — and it is the only thing standing between a backfill and
     * somebody else's writing.
     */
    private const OPENER_SIGNATURES = [
        'This thread opens before the game and stays here afterwards.',
        // The wording before that one. 51 of the 87 threads on the first board
        // this ran against were opened by that version.
        'This thread goes live at kickoff and stays here afterwards.',
    ];

    /** What the current preview ends with, so a rerun is a no-op. */
    private const CURRENT_SIGNATURE = 'Thread is open — predictions, complaints and everything in between.';

    /** How long after a game a recap is still worth rewriting. */
    private const STATS_WINDOW_HOURS = 48;

    /** Recaps rewritten in one pass, so an hourly tick cannot run long. */
    private const ENRICH_BATCH = 40;

    /**
     * How long after kickoff a game is still worth opening a thread for.
     *
     * 🚨 Without it, installing this extension mid-season posts a thread for
     * every game ever played. The bound is on the game, not on the install
     * date, so it behaves the same however long the site has been running.
     */
    private const OPEN_WINDOW_HOURS = 6;

    public function __construct(
        protected ConnectionInterface $db,
        protected Settings $settings,
        protected BoxScore $boxScore,
        protected ExtensionManager $extensions,
        protected Config $config,
        protected LoggerInterface $log,
        protected Sports $sports = new Sports()
    ) {
    }

    /** Opens threads for games about to kick off. */
    public function open(): int
    {
        $author = $this->author();

        if ($author === null) {
            return 0;
        }

        $now = Carbon::now();
        $opened = 0;

        $games = PickEvent::query()
            /*
             * 🚨 `week.season` as well as the teams: the preview names the
             * week, and the SPORT it is written in is read off the season. Both
             * would otherwise be a lazy load per fixture — which on a Saturday
             * morning is two queries for every game about to kick off.
             */
            ->with(['homeTeam', 'awayTeam', 'week.season'])
            ->whereIn('status', [PickEvent::STATUS_SCHEDULED, PickEvent::STATUS_CLOSED])
            ->where('match_date', '<=', $now->copy()->addMinutes($this->settings->leadMinutes()))
            ->where('match_date', '>', $now->copy()->subHours(self::OPEN_WINDOW_HOURS))
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('gameday_threads')
                    ->whereColumn('gameday_threads.event_id', 'picks_events.id');
            })
            ->orderBy('match_date')
            ->get();

        foreach ($games as $game) {
            /*
             * 🚨 An unannounced kickoff is a placeholder of midnight Eastern,
             * and opening "three hours before" it posted every TBA game's
             * thread at 9pm the night before, saying it kicked off at
             * midnight. Until the time is known, the picks lock (8am Eastern on
             * game day) stands in for it.
             */
            if ($game->time_tbd && $game->cutoff_date !== null
                && $game->cutoff_date->gt($now->copy()->addMinutes($this->settings->leadMinutes()))) {
                continue;
            }

            /*
             * 🚨 One game that cannot be opened must not hold back the rest.
             * The games come in kickoff order and every minute starts again
             * from the top, so an exception here used to stop every LATER
             * game from ever getting its thread. It is logged and skipped, and
             * the next minute tries it again.
             */
            try {
                if ($this->openOne($game, $author)) {
                    $opened++;
                }
            } catch (\Throwable $e) {
                $this->log->error("[gameday] could not open a thread for event {$game->id}: {$e->getMessage()}");
            }
        }

        return $opened;
    }

    /** Marks kicked-off threads as being played. */
    public function start(): int
    {
        $started = 0;

        $rows = GamedayThread::query()
            ->where('state', GamedayThread::OPEN)
            ->get();

        foreach ($rows as $row) {
            $game = PickEvent::find($row->event_id);

            if ($game === null || Carbon::now()->lt($game->match_date)) {
                continue;
            }

            // An unannounced kickoff's time is a placeholder, so it cannot say
            // the game has started; the feed's own status does that instead.
            if ($game->time_tbd && $game->status === PickEvent::STATUS_SCHEDULED) {
                continue;
            }

            if ($this->settings->stickyWhileLive()) {
                $this->setSticky($row->discussion_id, true);
            }

            $row->state = GamedayThread::LIVE;
            $row->live_at = Carbon::now();
            $row->save();

            $started++;
        }

        return $started;
    }

    /** Resolves finished games and leaves the recap behind. */
    public function resolve(): int
    {
        $author = $this->author();
        $resolved = 0;

        $rows = GamedayThread::query()
            ->whereIn('state', [GamedayThread::OPEN, GamedayThread::LIVE])
            ->get();

        foreach ($rows as $row) {
            $game = PickEvent::with(['homeTeam', 'awayTeam', 'week.season'])->find($row->event_id);

            if ($game === null || $game->status !== PickEvent::STATUS_FINISHED) {
                continue;
            }

            if ($this->settings->stickyWhileLive()) {
                $this->setSticky($row->discussion_id, false);
            }

            $box = $this->boxScore->forEvent((int) $game->id);
            $postId = null;

            if ($this->settings->recaps() && $author !== null) {
                $postId = $this->post($row->discussion_id, $author, $this->recap($game)->text($this->game($game), $box));
            }

            /*
             * 🚨 `stats_at` is set only when the recap already HAS statistics —
             * which happens when a game settles late enough that Picks got the
             * box score first. Leaving it null the rest of the time is what
             * puts the thread in front of `enrich()`.
             */
            $row->state = GamedayThread::RESOLVED;
            $row->recap_post_id = $postId;
            $row->stats_at = $postId !== null && $this->recap($game)->usable($box) ? Carbon::now() : null;
            $row->resolved_at = Carbon::now();
            $row->save();

            $resolved++;
        }

        return $resolved;
    }

    /**
     * Rewrites recaps that were posted before the box score arrived.
     *
     * 🚨 The recap goes up the moment a game settles, when the statistics do
     * not exist yet — the provider publishes them minutes to hours later.
     * Waiting would delay the one thing everybody in the thread is waiting for;
     * a second post would be noise. So the first post is the score and this
     * fills it out in place.
     *
     * 🚨 It gives up after two days. A game the provider never covered would
     * otherwise be re-examined for ever, and a recap that never gains
     * statistics is a perfectly good recap — it is the one every game got
     * before any of this existed.
     */
    public function enrich(): int
    {
        if (! $this->settings->recaps() || ! $this->boxScore->available()) {
            return 0;
        }

        $author = $this->author();

        if ($author === null) {
            return 0;
        }

        $rewritten = 0;

        $rows = GamedayThread::query()
            ->where('state', GamedayThread::RESOLVED)
            ->whereNull('stats_at')
            ->whereNotNull('recap_post_id')
            ->where('resolved_at', '>', Carbon::now()->subHours(self::STATS_WINDOW_HOURS))
            ->limit(self::ENRICH_BATCH)
            ->get();

        foreach ($rows as $row) {
            $box = $this->boxScore->forEvent((int) $row->event_id);

            /*
             * 🚨 Whether a box score is usable does not depend on the sport —
             * it is two sides with figures in them — but the game is loaded
             * first anyway, so there is one `recap($game)` in this method
             * rather than one that takes the game and one that quietly does
             * not. The eager load is two queries either way.
             */
            $game = PickEvent::with(['homeTeam', 'awayTeam', 'week.season'])->find($row->event_id);

            if (! $this->recap($game)->usable($box)) {
                continue;
            }

            $post = CommentPost::find($row->recap_post_id);

            if ($game === null || $post === null) {
                /*
                 * The post was deleted, or the game was. Marked done rather
                 * than retried for two days over something that will never
                 * come back.
                 */
                $row->stats_at = Carbon::now();
                $row->save();

                continue;
            }

            $post->setContentAttribute($this->recap($game)->text($this->game($game), $box), $author);
            $post->save();

            $row->stats_at = Carbon::now();
            $row->save();

            $rewritten++;
        }

        return $rewritten;
    }

    /**
     * Rewrites opening posts written before the fixture carried a lead-in.
     *
     * 🚨 Lives here rather than in the command, alongside the code that WROTE
     * those posts. What counts as an opener this extension generated, and what
     * it should say now, are the same question `openOne()` answers — and a copy
     * of that judgement in a console command is a copy that drifts the first
     * time the preview changes.
     *
     * 🚨 THREE conditions before anything is touched, and they are the reason
     * this is safe on a live board: the post must be the discussion's first, it
     * must have been posted by the account Game Day posts as and never edited
     * by anyone, and its text must still be a shape this extension generated.
     * A post somebody has edited is somebody's writing.
     *
     * @param  callable(string, string): void|null $report
     * @return array{rewritten: int, skipped: int, retitled: int}
     */
    public function rewriteOpeners(
        int $limit = 200,
        bool $withTitles = false,
        bool $includeCurrent = false,
        bool $dryRun = false,
        ?callable $report = null,
        ?string $state = null,
        bool $upcomingOnly = false
    ): array {
        $author = $this->author();

        $rewritten = 0;
        $skipped = 0;
        $retitled = 0;

        if ($author === null) {
            return compact('rewritten', 'skipped', 'retitled');
        }

        $rows = GamedayThread::query()
            ->when($state !== null, fn ($q) => $q->where('state', $state))
            /*
             * 🚨 Frozen from kickoff. "#18 Texas A&M at Auburn" is the true
             * title of a game played while they were eighteenth, and Picks
             * stops moving the rank at the same moment — so a game under way
             * or over is history, not something to keep current.
             */
            ->when($upcomingOnly, fn ($q) => $q->whereIn('event_id', PickEvent::query()->select('id')->where('match_date', '>', Carbon::now())))
            ->orderByDesc('id')
            ->get();

        /*
         * 🚨 Loaded once for the whole pass rather than per thread. This runs
         * hourly over every thread waiting for its game, and three lookups per
         * thread was three queries for every game on a Saturday's slate.
         */
        $games = PickEvent::with(['homeTeam', 'awayTeam', 'week.season'])->whereIn('id', $rows->pluck('event_id'))->get()->keyBy('id');
        $discussions = Discussion::whereIn('id', $rows->pluck('discussion_id'))->get()->keyBy('id');
        $posts = CommentPost::whereIn('id', $discussions->pluck('first_post_id')->filter())->get()->keyBy('id');

        foreach ($rows as $row) {
            if ($rewritten >= $limit) {
                break;
            }

            $game = $games->get($row->event_id);
            $discussion = $discussions->get($row->discussion_id);

            if ($game === null || $discussion === null) {
                $skipped++;

                continue;
            }

            $post = $posts->get($discussion->first_post_id);
            $content = (string) $post?->content;

            /*
             * 🚨 edited_at is set only when a person edits through Flarum; this
             * method's own rewrite saves content without touching it. So an
             * edit that kept the closing line is still never overwritten.
             *
             * The opener and the title are judged apart: a moderator who
             * rewrote the post has not thereby renamed the thread, and the
             * other way round.
             */
            $ours = $post !== null
                && (int) $post->user_id === (int) $author->id
                && $post->edited_at === null
                && $this->isGeneratedOpener($content, $includeCurrent);

            $text = $ours ? $this->preview($game)->text($this->previewOf($game)) : $content;
            $textChanges = $text !== $content;

            $title = $withTitles ? $this->title($game) : $discussion->title;
            $titleChanges = $withTitles && $title !== $discussion->title && $this->isGeneratedTitle($discussion->title, $game);

            // Nothing new to say is not a rewrite. A rerun over a season should
            // cost nothing and change nothing.
            if (! $textChanges && ! $titleChanges) {
                $skipped++;

                continue;
            }

            if ($report !== null) {
                $report($titleChanges ? $discussion->title.'  ->  '.$title : $discussion->title, $text);
            }

            if (! $dryRun) {
                if ($textChanges) {
                    $post->setContentAttribute($text, $author);
                    $post->save();
                }

                if ($titleChanges) {
                    /*
                     * 🚨 Written straight onto the model, NOT through the rename
                     * command. Flarum's rename posts an event into the
                     * discussion — "X changed the title" — and a backfill that
                     * did that would push sixty of them into sixty threads and
                     * bump every one of them to the top of the board.
                     */
                    $discussion->title = $title;
                    $discussion->save();
                }
            }

            if ($titleChanges) {
                $retitled++;
            }

            $rewritten++;
        }

        return compact('rewritten', 'skipped', 'retitled');
    }

    /* -------------------------------------------------------------- private */

    /**
     * Whether this post is still one this extension wrote.
     *
     * 🚨 Matched on the CLOSING line, not on "kicks off". A member opening
     * their own thread may well write "kicks off in an hour"; nobody writes
     * these sentences. Each has been the last line of every generated opener of
     * its era, which makes it a signature rather than a guess about wording.
     */
    protected function isGeneratedOpener(string $content, bool $includeCurrent): bool
    {
        /*
         * 🚨 EVERY closing line this extension has ever written, not just the
         * last one. Found the hard way on a board with 87 game threads on it:
         * matching only the most recent wording rewrote 35 of them and silently
         * declined the other 51, which were opened by an earlier version whose
         * sentence was "goes live at kickoff" rather than "opens before the
         * game". They looked, to the command, exactly like posts a person had
         * written.
         *
         * So this list only ever grows. A line retired here is a set of threads
         * that quietly stops being maintained.
         */
        foreach (self::OPENER_SIGNATURES as $signature) {
            if (str_contains($content, $signature)) {
                return true;
            }
        }

        // The English line, and whatever the forum's language file says instead.
        return $includeCurrent
            && (str_contains($content, self::CURRENT_SIGNATURE) || str_contains($content, Words::t('api.preview.signature')));
    }

    /**
     * Whether the thread still has the title this extension gave it.
     *
     * 🚨 The matchup with ANY rank, or none, on either side — "Texas A&M at
     * Auburn", "#18 Texas A&M at #9 Auburn" — because the rank in it is the one
     * the poll had when the title was last written, and that is exactly what is
     * being brought up to date. Anything else is a title somebody renamed, and
     * renaming it back would undo a moderator's decision, silently, across a
     * whole season.
     */
    protected function isGeneratedTitle(string $title, PickEvent $game): bool
    {
        $ranked = preg_quote(Words::t('api.thread.ranked', ['rank' => "\x01", 'name' => "\x02"]), '/');

        $side = function (string $name) use ($ranked): string {
            $name = preg_quote($name, '/');

            return '(?:'.strtr($ranked, ["\x01" => '\d+', "\x02" => $name]).'|'.$name.')';
        };

        $pattern = strtr(preg_quote(trim($this->matchup($game, "\x03", "\x04")), '/'), [
            "\x03" => $side($this->awayName($game)),
            "\x04" => $side($this->homeName($game)),
        ]);

        return preg_match('/^'.$pattern.'$/u', $title) === 1;
    }

    protected function openOne(PickEvent $game, User $author): bool
    {
        $title = $this->title($game);

        return $this->db->transaction(function () use ($game, $author, $title) {
            $discussion = Discussion::start($title, $author);
            $discussion->save();

            $post = $this->post($discussion->id, $author, $this->preview($game)->text($this->previewOf($game)), $discussion);

            if ($post === null) {
                return false;
            }

            $this->tag($discussion, $game);

            GamedayThread::create([
                'event_id' => $game->id,
                'discussion_id' => $discussion->id,
                'state' => GamedayThread::OPEN,
                'opened_at' => Carbon::now(),
            ]);

            return true;
        });
    }

    /**
     * Posts into a discussion, and keeps the discussion's own counters honest.
     *
     * 🚨 `refreshLastPost` and `refreshCommentCount` are not optional. A post
     * inserted without them leaves a discussion whose listing row says it has
     * no replies and was last active when it was created — which is what a
     * board sorts by.
     */
    protected function post(int $discussionId, User $author, string $content, ?Discussion $discussion = null): ?int
    {
        $discussion ??= Discussion::find($discussionId);

        if ($discussion === null) {
            return null;
        }

        $post = new CommentPost();
        $post->discussion_id = $discussion->id;
        $post->user_id = $author->id;
        $post->created_at = Carbon::now();
        $post->setContentAttribute($content, $author);
        $post->save();

        if ($discussion->first_post_id === null) {
            $discussion->setFirstPost($post);
        }

        $discussion->setLastPost($post);
        $discussion->refreshLastPost();
        $discussion->refreshCommentCount();
        $discussion->save();

        return (int) $post->id;
    }

    /**
     * Puts the discussion in a tag.
     *
     * 🚨 The home team's tag, then the away team's, then whatever the operator
     * named. A board with no tags extension at all skips this entirely rather
     * than failing.
     *
     * 🚨 A neutral site changes NOTHING here, and this comment used to claim it
     * did. A game at a neutral venue still has a designated home and away team
     * — the feed says which, and the only thing the flag changes is that the
     * title reads "A vs B" rather than "A at B". The fallback earns its keep
     * when NEITHER team has been mapped to a tag, which is a fact about the
     * mapping and not about the venue.
     */
    protected function tag(Discussion $discussion, PickEvent $game): void
    {
        if (! $this->extensions->isEnabled('flarum-tags')) {
            return;
        }

        $tagId = 0;

        foreach ([$game->home_team_id, $game->away_team_id] as $teamId) {
            $mapped = TeamTag::where('team_id', (int) $teamId)->value('tag_id');

            if ($mapped) {
                $tagId = (int) $mapped;
                break;
            }
        }

        $tagId = $tagId ?: $this->settings->fallbackTagId();

        if ($tagId < 1 || ! $this->db->table('tags')->where('id', $tagId)->exists()) {
            return;
        }

        $this->db->table('discussion_tag')->insertOrIgnore([
            'discussion_id' => $discussion->id,
            'tag_id' => $tagId,
        ]);
    }

    /** @param bool $sticky */
    protected function setSticky(int $discussionId, bool $sticky): void
    {
        if (! $this->extensions->isEnabled('flarum-sticky')) {
            return;
        }

        $this->db->table('discussions')->where('id', $discussionId)->update(['is_sticky' => $sticky]);
    }

    protected function author(): ?User
    {
        $id = $this->settings->authorId();

        return $id > 0 ? User::find($id) : null;
    }

    /**
     * The recap for one game, in that game's own sport.
     *
     * 🚨 The sport comes from the GAME's season, not from the setting, whenever
     * the season names a league. A board following the NFL and the Premier
     * League has both on the same forum on the same Sunday, and one setting
     * would describe half of them in the wrong vocabulary — talking about yards
     * and turnovers under a 2–2 draw.
     *
     * 🚨 The setting is the fallback rather than dead weight: a season created
     * before any of this existed carries the default league, and an operator
     * following one competition should not have to set the sport again on every
     * season they create.
     */
    protected function recap(?PickEvent $game = null): Recap
    {
        return new Recap(
            $this->settings->emphasis(
                fn (string $extension): bool => $this->extensions->isEnabled($extension)
            ),
            $this->sports->get($this->sportFor($game)),
        );
    }

    protected function sportFor(?PickEvent $game): string
    {
        // picks declares week() without a return type, so the relation is read
        // as an attribute.
        $season = $game?->getAttribute('week')?->season;

        if ($season !== null && method_exists($season, 'leagueDefinition')) {
            $sport = $season->leagueDefinition()->sport;

            /*
             * 🚨 Only when this build actually HAS that sport. Picks can name a
             * league whose vocabulary was added there and not here — the two are
             * separate extensions on separate release lines — and the registry's
             * own fallback would then quietly answer gridiron. Falling through
             * to the setting instead at least uses a value somebody chose.
             */
            if ($this->sports->has($sport)) {
                return $sport;
            }
        }

        return $this->settings->sport();
    }

    /** @return array{home_name: string, away_name: string, home_score: int, away_score: int} */
    protected function game(PickEvent $game): array
    {
        return [
            'home_name' => $this->homeName($game),
            'away_name' => $this->awayName($game),
            'home_score' => (int) $game->home_score,
            'away_score' => (int) $game->away_score,
        ];
    }

    protected function title(PickEvent $game): string
    {
        // Away team first: "Alabama at Auburn" is how anybody would say it.

        /*
         * 🚨 The rank in the title is the FIXTURE'S, which Picks keeps current
         * until the game is played and then freezes — so "#4 Alabama at
         * Wisconsin" is still what that game was a year afterwards, however far
         * the poll has moved since. The hourly enrich pass rewrites it while
         * the game is still to come; a rank kept on the CLUB would have to be
         * rewritten every Sunday for ever, or lie.
         *
         * An unranked team is named plainly, so a board whose feed carries no
         * ranks at all gets exactly the titles it got before.
         */
        return trim($this->matchup(
            $game,
            $this->ranked($this->awayName($game), (int) $game->away_rank),
            $this->ranked($this->homeName($game), (int) $game->home_rank)
        ));
    }

    /** "Alabama at Auburn", or "Alabama vs Auburn" at a neutral site. */
    protected function matchup(PickEvent $game, string $away, string $home): string
    {
        return Words::t($game->neutral_site ? 'api.thread.matchup_vs' : 'api.thread.matchup_at', ['away' => $away, 'home' => $home]);
    }

    protected function homeName(PickEvent $game): string
    {
        return (string) ($game->homeTeam->name ?? Words::t('api.thread.home'));
    }

    protected function awayName(PickEvent $game): string
    {
        return (string) ($game->awayTeam->name ?? Words::t('api.thread.away'));
    }

    /** "#12 Alabama", or just "Alabama". */
    protected function ranked(string $name, int $rank): string
    {
        return $rank > 0 ? Words::t('api.thread.ranked', ['rank' => (string) $rank, 'name' => $name]) : $name;
    }

    /**
     * The preview for one game, in that game's own sport.
     *
     * 🚨 Built exactly like `recap()` and for the same reason — the vocabulary
     * follows the FIXTURE'S league rather than one setting, so a board carrying
     * the NFL and the Premier League on the same Sunday does not tell half of
     * them that kick-off is a kickoff.
     */
    protected function preview(?PickEvent $game = null): Preview
    {
        return new Preview(
            $this->settings->emphasis(
                fn (string $extension): bool => $this->extensions->isEnabled($extension)
            ),
            $this->sports->get($this->sportFor($game)),
            $this->settings->timezone(),
        );
    }

    /**
     * Everything the preview is allowed to know about a game.
     *
     * 🚨 Assembled here rather than handing `Preview` the model, so the thing
     * that writes the post cannot reach for a relation and fire a query per
     * fixture — and so what it says can be asserted in a test with no database
     * anywhere near it. Same contract as `game()` above, for the same reasons.
     *
     * @return array<string, mixed>
     */
    protected function previewOf(PickEvent $game): array
    {
        return [
            'home_name' => $this->homeName($game),
            'away_name' => $this->awayName($game),
            'home_rank' => (int) $game->home_rank,
            'away_rank' => (int) $game->away_rank,
            'home_record' => (string) $game->home_record,
            'away_record' => (string) $game->away_record,
            /*
             * 🚨 The conference comes off the TEAMS, which is where Picks
             * already keeps it. A conference game is then two strings being
             * equal, and there is no third copy of the fact to drift out of
             * step with them.
             */
            'home_conference' => (string) ($game->homeTeam->conference ?? ''),
            'away_conference' => (string) ($game->awayTeam->conference ?? ''),
            'neutral_site' => (bool) $game->neutral_site,
            'kickoff' => $game->match_date,
            'kickoff_tbd' => (bool) $game->time_tbd,
            'venue' => (string) $game->venue,
            'venue_city' => (string) $game->venue_city,
            // A US channel means nothing to a board outside the US; the switch
            // that hides where to watch hides the channel here too.
            'broadcast' => $this->settings->watchEnabled() ? (string) $game->broadcast : '',
            'week' => (string) ($game->week->name ?? ''),
            /*
             * 🚨 Built from the week's own id, so the link lands on the round
             * this game belongs to rather than on whatever week is current when
             * somebody reads it — which, for a preview written days ahead, is
             * not the same thing.
             */
            'picks_url' => $game->week_id
                ? rtrim((string) $this->config->url(), '/').'/picks/week/'.(int) $game->week_id
                : '',
        ];
    }
}
