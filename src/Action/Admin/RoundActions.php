<?php

declare(strict_types=1);

namespace JuryTool\Action\Admin;

use Doctrine\ORM\EntityManagerInterface;
use JuryTool\Domain\Entity\Campaign;
use JuryTool\Domain\Entity\Round;
use JuryTool\Domain\Entity\RoundImage;
use JuryTool\Domain\Entity\RoundJuror;
use JuryTool\Domain\Entity\User;
use JuryTool\Domain\Entity\Vote;
use JuryTool\Domain\Enum\RoundState;
use JuryTool\Domain\Enum\SourceType;
use JuryTool\Domain\Enum\VotingMethod;
use JuryTool\Middleware\AuthenticationMiddleware;
use JuryTool\Service\ActivityLogger;
use JuryTool\Domain\Entity\RoundSource;
use JuryTool\Service\AccessControl;
use JuryTool\Service\ImportService;
use JuryTool\Service\AssignmentService;
use JuryTool\Service\MeetingService;
use JuryTool\Service\RoundDerivationService;
use JuryTool\Service\RoundPopulationService;
use JuryTool\Service\StatisticsService;
use JuryTool\Support\DerivationCriteria;
use JuryTool\Support\CampaignSlug;
use JuryTool\Support\DomainException;
use JuryTool\Support\Json;
use JuryTool\Infrastructure\Commons\CommonsClient;
use JuryTool\Support\Presenter;
use JuryTool\Support\WikitextGallery;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Round configuration, lifecycle, jurors, statistics and exports.
 */
class RoundActions
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RoundPopulationService $population,
        private readonly RoundDerivationService $derivation,
        private readonly StatisticsService $statistics,
        private readonly AssignmentService $assignments,
        private readonly ActivityLogger $log,
        private readonly MeetingService $meetings,
        private readonly AccessControl $access,
        private readonly ImportService $import,
        private readonly CommonsClient $commons,
    ) {
    }

    /**
     * Imports this round's own Commons source.
     *
     * Parallel rounds of a campaign — Trees, Rivers — each gather their own
     * category, so importing belongs to the round rather than the campaign.
     */
    /**
     * How many files the round's category holds, before importing any.
     *
     * Asked on its own so the coordinator sees the size of the job before
     * starting it, and so a long import reports against a known total
     * rather than counting up from nothing. One replica query, which is
     * why it is cheap enough to offer at all.
     */
    public function importPreview(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $category = $round->getSourceCategory();

        if ($category === null || $category === '') {
            throw DomainException::badRequest('This round has no Commons category to import from.');
        }

        return Json::write($response, [
            'category' => $category,
            // Null off the replica: the API cannot count a category without
            // reading it, and the UI says so rather than inventing a total.
            'total' => $this->import->countCategory($category),
            'source' => $this->import->metadataSource(),
        ]);
    }

    public function import(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);
        $actor = $this->actor($request);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $outcome = $this->import->importRoundSource($round, $actor);
        $population = $this->population->populate($round, $outcome['images']);

        $this->log->record(
            $actor,
            'round.import',
            sprintf(
                'Imported %d file(s) into "%s"',
                $outcome['result']->processed,
                $round->getName(),
            ),
            'Round',
            $round->getId(),
            $outcome['result']->toArray(),
            $request,
        );

        return Json::write($response, [
            'import' => $outcome['result']->toArray(),
            'warnings' => $outcome['warnings'],
            'population' => $population->toArray(),
            'sources' => $this->sources($round),
        ]);
    }

    /**
     * Retries an import that failed or stopped partway.
     *
     * Large categories can take minutes and fail on a timeout; because the
     * pool matches on Commons page id, a retry resumes rather than
     * duplicating what was already fetched.
     */
    public function retryImport(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);
        $actor = $this->actor($request);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $source = $this->em->getRepository(RoundSource::class)->find((int) $args['sourceId']);

        if ($source === null || $source->getRound()->getId() !== $round->getId()) {
            throw DomainException::notFound('Import');
        }

        $outcome = $this->import->retryRoundSource($source);
        $population = $this->population->populate($round, $outcome['images']);

        $this->log->record(
            $actor,
            'round.import_retry',
            sprintf(
                'Retried import of "%s" (attempt %d)',
                $round->getName(),
                $source->getAttemptCount(),
            ),
            'Round',
            $round->getId(),
            request: $request,
        );

        return Json::write($response, [
            'import' => $outcome['result']->toArray(),
            'warnings' => $outcome['warnings'],
            'population' => $population->toArray(),
            'sources' => $this->sources($round),
        ]);
    }

    /**
     * Candidate score thresholds with the resulting image count, so a
     * coordinator can pick a cutoff by the shortlist size it produces.
     */
    public function thresholds(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        return Json::write($response, [
            'thresholds' => $this->derivation->thresholdOptions($round),
        ]);
    }

    /** The round's import history, including any that failed. */
    private function sources(Round $round): array
    {
        $sources = $this->em->getRepository(RoundSource::class)
            ->findBy(['round' => $round], ['importedAt' => 'DESC']);

        return array_map(
            static fn (RoundSource $s): array => [
                'id' => $s->getId(),
                'summary' => $s->summary(),
                'filesSeen' => $s->getFilesSeen(),
                'filesAdded' => $s->getFilesAdded(),
                'isComplete' => $s->isComplete(),
                'hasFailed' => $s->hasFailed(),
                'errorMessage' => $s->getErrorMessage(),
                'attemptCount' => $s->getAttemptCount(),
                'warnings' => $s->getWarnings(),
                'importedBy' => $s->getImportedBy(),
                'importedAt' => $s->getImportedAt()->format(\DateTimeInterface::ATOM),
            ],
            $sources,
        );
    }

    /**
     * Opens a final jury meeting on this round's results.
     *
     * The panel that judged the round carries over and agrees one shared
     * ranking together, rather than voting again independently.
     */
    public function createMeeting(Request $request, Response $response, array $args): Response
    {
        $source = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $source);

        $body = Json::body($request);

        $topN = Json::int($body, 'topN', 0);

        $meeting = $this->meetings->createFromRound(
            $source,
            Json::optionalString($body, 'name') ?? ($source->getName() . ' — final meeting'),
            $topN > 0 ? $topN : null,
        );

        $this->log->record(
            $this->actor($request),
            'meeting.create',
            sprintf('Opened jury meeting "%s" on %s', $meeting->getName(), $source->getName()),
            'Round',
            $meeting->getId(),
            request: $request,
        );

        return Json::write($response, ['round' => Presenter::round($meeting)], 201);
    }

    /** The signed-in user, for audit entries. */
    private function actor(Request $request): ?User
    {
        $actor = $request->getAttribute(AuthenticationMiddleware::USER_ATTRIBUTE);

        return $actor instanceof User ? $actor : null;
    }

    /**
     * The signed-in user, for permission checks.
     *
     * Distinct from actor() because a missing user means something quite
     * different to the two: an audit entry can be recorded without an
     * attributable author, but a permission check that cannot name the
     * caller has nobody to check and must refuse rather than wave the
     * request through — which is what `if ($actor !== null)` around a
     * guard silently did.
     */
    private function requireActor(Request $request): User
    {
        return $this->actor($request) ?? throw DomainException::unauthorized();
    }

    /**
     * Re-deals images across the panel.
     *
     * Activation allocates automatically; this is for afterwards — when a
     * juror is added, or more images are imported, and the new work needs
     * spreading across the round.
     */
    public function allocate(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        if ($round->getState()->isFinal()) {
            throw new DomainException('A finalized round cannot be re-allocated.');
        }

        $result = $this->assignments->allocate($round);

        return Json::write($response, [
            'allocation' => $result,
            'jurors' => $this->statistics->jurorProgress($round),
        ]);
    }

    /** Full round view for the coordinator dashboard. */
    public function show(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        // This page carries jurors' names and their progress, so reading it
        // is scoped exactly like acting on it: an organizer of this
        // campaign, or the lead of the project it belongs to. It was open
        // to anyone holding an organizer role anywhere in the tool.
        $this->access->requireRoundAccess($this->requireActor($request), $round);

        return Json::write($response, [
            'round' => Presenter::round($round),
            'statistics' => $this->statistics->roundSummary($round),
            'jurors' => $this->statistics->jurorProgress($round),
            'sources' => $this->sources($round),
            // Everything this screen offers needs the access just checked,
            // so reaching it at all settles the question. Kept in the
            // payload because the screen still branches on it.
            'canManage' => true,
        ]);
    }

    /**
     * Creates a round in the campaign and fills it from the campaign's
     * master pool.
     */
    public function create(Request $request, Response $response, array $args): Response
    {
        $campaign = CampaignSlug::find($this->em, $args['campaignId']);

        if ($campaign === null) {
            throw DomainException::notFound('Campaign');
        }

        // Creating a round is scoped like every other change to it: the
        // route middleware only establishes that the caller organizes
        // *something*, which was the whole gap here — an organizer of one
        // campaign could add rounds to any other campaign in the tool.
        $this->access->requireOrganizer($this->requireActor($request), $campaign);

        $body = Json::body($request);

        $round = new Round($campaign, Json::requireString($body, 'name'));
        $this->applySettings($round, $body);

        $this->em->persist($round);
        $this->em->flush();

        $this->applyJurors($round, $body, $this->actor($request));

        $population = null;

        // Saving a round no longer reads its category. A Commons category
        // of several thousand files took long enough that the request
        // looked hung, and a failure part-way through lost the round along
        // with the import — the coordinator had to fill the form again.
        // Importing is now its own step, started from the round page.
        //
        // A round without a category of its own is still filled from the
        // campaign pool, which is only a local copy and costs nothing.
        if (Json::bool($body, 'populate', true)
            && !$round->hasOwnSource()
            && $campaign->hasBeenImported()
        ) {
            $population = $this->population->populateFromCampaignPool($round)->toArray();
        }

        $this->log->record(
            $this->actor($request),
            'round.create',
            sprintf('Created round "%s" in %s', $round->getName(), $campaign->getName()),
            'Round',
            $round->getId(),
            $population,
            $request,
        );

        return Json::write($response, [
            'round' => Presenter::round($round),
            'population' => $population,
        ], 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        if ($round->getState()->isFinal()) {
            throw new DomainException('A finalized round can no longer be edited.');
        }

        $body = Json::body($request);

        if (($name = Json::optionalString($body, 'name')) !== null) {
            $round->setName($name);
        }

        $this->applySettings($round, $body);
        $this->applyJurors($round, $body, $this->actor($request));

        $this->em->flush();

        // A round created with a category that turned out empty or
        // near-miss — or edited before the campaign had finished importing
        // — never got past create()'s populate step, and stayed silently
        // empty from then on: reapplyRules below only re-evaluates images
        // already in the round, so a round with none stays with none no
        // matter how many times its settings are edited afterwards. If the
        // round still has no images of its own and no source to import
        // (the coordinator just cleared the category, say), fill it from
        // the campaign pool the same way create() would have, rather than
        // leaving the coordinator to work out that the round needs
        // recreating from scratch.
        $population = null;

        if ($round->getImages()->isEmpty()
            && !$round->isDerived()
            && !$round->hasOwnSource()
            && $round->getCampaign()->hasBeenImported()
        ) {
            $population = $this->population->populateFromCampaignPool($round)->toArray();
        }

        // Changing the file settings changes which images qualify, so the
        // rules are re-applied to images that have not yet been voted on.
        // Skipped when populate just ran: it already evaluated every image
        // it added against the current settings, so there is nothing left
        // to re-apply.
        $reapplied = null;

        if ($population === null && isset($body['fileSettings'])) {
            $reapplied = $this->population->reapplyRules($round)->toArray();
        }

        return Json::write($response, [
            'round' => Presenter::round($round),
            'population' => $population,
            'reapplied' => $reapplied,
        ]);
    }

    /** Moves the round through its lifecycle: activate, pause, finalize. */
    public function transition(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $target = RoundState::tryFrom((string) ($args['state'] ?? ''));

        if ($target === null) {
            throw DomainException::badRequest('Unknown round state.');
        }

        $previous = $round->getState();
        $this->population->transition($round, $target);

        $this->log->record(
            $this->actor($request),
            'round.' . $target->value,
            sprintf(
                'Moved round "%s" from %s to %s',
                $round->getName(),
                $previous->value,
                $target->value,
            ),
            'Round',
            $round->getId(),
            request: $request,
        );

        return Json::write($response, [
            'round' => Presenter::round($round),
            'statistics' => $this->statistics->roundSummary($round),
        ]);
    }

    /**
     * Every round in the tool, for the admin dashboard.
     *
     * The dashboard used to gather rounds by requesting each campaign in
     * turn, all at once — one request per campaign on top of the rest of
     * the page, which on Toolforge's few PHP workers was enough to have
     * some of them dropped. One query answers it.
     */
    public function listAll(Request $request, Response $response): Response
    {
        $rounds = $this->em->createQueryBuilder()
            ->select('r', 'c')
            ->from(Round::class, 'r')
            ->join('r.campaign', 'c')
            ->orderBy('c.createdAt', 'DESC')
            ->addOrderBy('r.sequence', 'ASC')
            ->getQuery()
            ->getResult();

        return Json::write($response, [
            'rounds' => array_map(static fn (Round $r): array => Presenter::round($r), $rounds),
        ]);
    }

    /**
     * Reopens a round that was finalized by mistake.
     *
     * Every other round action here is the organizer's to take. This one is
     * not: finalizing is what makes results publishable, so undoing it is an
     * admin correction rather than a normal step in running a contest, and
     * keeping it off the organizer's lifecycle buttons is what stops the
     * undo from sitting next to the mistake.
     */
    public function reopen(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireAdmin($this->requireActor($request));

        $previous = $round->getState();
        $this->population->reopen($round);

        $this->log->record(
            $this->actor($request),
            'round.reopen',
            sprintf(
                'Reopened round "%s" from %s to %s',
                $round->getName(),
                $previous->value,
                $round->getState()->value,
            ),
            'Round',
            $round->getId(),
            request: $request,
        );

        return Json::write($response, [
            'round' => Presenter::round($round),
            'statistics' => $this->statistics->roundSummary($round),
        ]);
    }

    /**
     * Hands a juror's seat to a different Wikimedia user.
     *
     * Used when someone stops participating mid-round. The votes already
     * cast on that seat move with it, so quorum counts stay intact and the
     * incoming juror can revise any inherited vote if it is disputed.
     */
    public function replaceJuror(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        if ($round->getState()->isFinal()) {
            throw new DomainException('Jurors cannot be changed on a finalized round.');
        }

        $juror = $this->em->getRepository(RoundJuror::class)->find((int) $args['jurorId']);

        if ($juror === null || $juror->getRound()->getId() !== $round->getId()) {
            throw DomainException::notFound('Juror');
        }

        $actor = $this->actor($request);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $username = User::canonicaliseUsername(
            Json::requireString(Json::body($request), 'username')
        );

        foreach ($round->getJurors() as $existing) {
            if ($existing->getId() !== $juror->getId() && $existing->getUsername() === $username) {
                throw DomainException::badRequest(
                    sprintf('%s is already a juror in this round.', $username)
                );
            }
        }

        $previous = $juror->getUsername();
        $juror->replaceWith($username);

        $this->em->flush();

        $this->log->record(
            $this->actor($request),
            'round.replace_juror',
            sprintf(
                'Replaced juror %s with %s in round "%s"',
                $previous,
                $username,
                $round->getName(),
            ),
            'Round',
            $round->getId(),
            ['from' => $previous, 'to' => $username],
            $request,
        );

        return Json::write($response, [
            'juror' => [
                'id' => $juror->getId(),
                'username' => $juror->getUsername(),
                'replacedUsername' => $juror->getReplacedUsername(),
            ],
            'message' => sprintf(
                'Replaced %s with %s. Votes already cast were transferred and can be edited.',
                $previous,
                $username,
            ),
            'jurors' => $this->statistics->jurorProgress($round),
        ]);
    }

    /** Images in the round, with their disqualification status. */
    public function images(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $query = $request->getQueryParams();

        $criteria = ['round' => $round];

        if (isset($query['disqualified'])) {
            $criteria['isDisqualified'] = filter_var($query['disqualified'], FILTER_VALIDATE_BOOL);
        }

        $limit = min(500, max(1, (int) ($query['limit'] ?? 100)));
        $offset = max(0, (int) ($query['offset'] ?? 0));

        // A query builder rather than findBy, so an organizer can find one
        // file by name — to disqualify it, say — among thousands.
        $build = function () use ($round, $criteria, $query) {
            $qb = $this->em->createQueryBuilder()
                ->from(RoundImage::class, 'ri')
                ->join('ri.image', 'ci')
                ->where('ri.round = :round')
                ->setParameter('round', $round);

            if (isset($criteria['isDisqualified'])) {
                $qb->andWhere('ri.isDisqualified = :dq')->setParameter('dq', $criteria['isDisqualified']);
            }

            $search = trim((string) ($query['search'] ?? ''));

            if ($search !== '') {
                // Titles are stored with spaces, as Commons displays them;
                // a name pasted from a URL has underscores instead.
                $term = str_replace('_', ' ', preg_replace('/^File:/i', '', $search) ?? $search);
                $qb->andWhere('ci.title LIKE :search')
                    ->setParameter('search', '%' . addcslashes($term, '%_\\') . '%');
            }

            return $qb;
        };

        $images = $build()->select('ri', 'ci')
            ->orderBy('ri.id', 'ASC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();

        $total = (int) $build()->select('COUNT(ri.id)')->getQuery()->getSingleScalarResult();

        return Json::write($response, [
            'images' => array_map(
                static fn (RoundImage $i): array => Presenter::imageForAdmin($i),
                $images,
            ),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /** Ranked results for the round. */
    public function results(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $includeDisqualified = filter_var(
            $request->getQueryParams()['includeDisqualified'] ?? false,
            FILTER_VALIDATE_BOOL,
        );

        return Json::write($response, [
            'round' => Presenter::round($round),
            'results' => $this->statistics->results($round, $includeDisqualified),
        ]);
    }

    /**
     * Downloads results as CSV, the plain entry list as text, or the
     * winners gallery as Commons wikitext — the export shapes coordinators
     * need for reporting, for feeding the next stage of a contest, and for
     * publishing the result.
     */
    public function export(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $format = strtolower((string) ($request->getQueryParams()['format'] ?? 'csv'));
        $results = $this->statistics->results($round);

        $slug = preg_replace('/[^a-z0-9]+/i', '-', $round->getName()) ?? 'round';

        if ($format === 'txt') {
            // One "File:Name" per line, the format Commons galleries and
            // the legacy tooling both consume.
            $lines = array_map(
                static fn (array $r): string => $r['title'],
                $results,
            );

            $response->getBody()->write(implode("\n", $lines) . "\n");

            return $response
                ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withHeader('Content-Disposition', "attachment; filename=\"$slug-entries.txt\"");
        }

        if ($format === 'gallery') {
            // The published winners page. Ten by default, the usual number
            // of placed winners on a Wiki Loves result page, but a campaign
            // that awards more can ask for them.
            $limit = max(1, (int) ($request->getQueryParams()['limit'] ?? 10));
            $winners = array_slice($results, 0, $limit);

            // Captions come from each file's own description on Commons.
            // Fetched only for the winners, not the whole round, since that
            // is a live API call and a round can hold thousands of images.
            // A failure here must not cost the coordinator the gallery: the
            // structure is the tedious part, and a caption placeholder is
            // easy to fill in by hand.
            $captions = [];

            try {
                $descriptions = $this->commons->descriptionsByTitle(
                    array_map(static fn (array $r): string => (string) $r['title'], $winners)
                );

                foreach ($winners as $row) {
                    $title = (string) $row['title'];
                    $key = preg_match('/^File:/i', $title) ? $title : 'File:' . $title;

                    if (isset($descriptions[$key])) {
                        $captions[(int) $row['position']] = $descriptions[$key];
                    }
                }
            } catch (\Throwable $e) {
                $this->log->record(
                    $this->actor($request),
                    'round.gallery',
                    sprintf(
                        'Captions could not be fetched for "%s"; the gallery was built without them',
                        $round->getName(),
                    ),
                    'Round',
                    $round->getId(),
                    context: ['error' => $e->getMessage()],
                    request: $request,
                );
            }

            $response->getBody()->write(
                WikitextGallery::render($results, $limit, $captions)
            );

            return $response
                ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withHeader('Content-Disposition', "attachment; filename=\"$slug-winners.txt\"");
        }

        $out = fopen('php://temp', 'r+');
        // Comments last, so the columns a spreadsheet sorts on stay where
        // they were; one cell per image, each remark prefixed with its juror.
        fputcsv($out, ['position', 'title', 'uploader', 'votes', 'average', 'total', 'resolution', 'url', 'comments'], escape: '');

        foreach ($results as $row) {
            fputcsv($out, [
                $row['position'],
                $row['title'],
                $row['uploader'],
                $row['voteCount'],
                $row['averageScore'],
                $row['totalScore'],
                $row['width'] . 'x' . $row['height'],
                $row['descriptionUrl'],
                implode("\n", array_map(
                    static fn (array $c): string => $c['juror'] . ': ' . $c['comment'],
                    $row['comments'],
                )),
            ], escape: '');
        }

        rewind($out);
        $response->getBody()->write((string) stream_get_contents($out));
        fclose($out);

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', "attachment; filename=\"$slug-results.csv\"");
    }

    /** Previews how many images given criteria would carry to a new round. */
    public function previewDerivation(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $criteria = DerivationCriteria::fromArray(Json::body($request));

        return Json::write($response, [
            'count' => $this->derivation->previewCount($round, $criteria),
            'criteria' => $criteria->describe($round->getVotingMethod(), $round->getMaxRating()),
        ]);
    }

    /** Creates the next round from this one's results. */
    public function derive(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);

        // The derived round lands in the same campaign, so organizing this
        // one is what authorises creating its successor.
        $this->access->requireRoundAccess($this->requireActor($request), $round);

        $body = Json::body($request);

        $derived = $this->derivation->derive(
            $round,
            Json::requireString($body, 'name'),
            DerivationCriteria::fromArray($body),
        );

        return Json::write($response, [
            'round' => Presenter::round($derived),
            'statistics' => $this->statistics->roundSummary($derived),
        ], 201);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $round = $this->find($args['id']);
        $actor = $this->actor($request);

        $this->access->requireRoundAccess($this->requireActor($request), $round);

        // An active round has jurors voting on it right now; removing it
        // outright would throw away work in progress without warning.
        // Pausing first is the deliberate step that says the round is
        // really meant to stop.
        if ($round->getState() === RoundState::Active) {
            throw DomainException::badRequest(
                'This round is active. Pause it before deleting it.'
            );
        }

        $name = $round->getName();
        $id = $round->getId();
        $campaignId = $round->getCampaign()->getId();
        $actorId = $actor?->getId();

        // Counted with a query rather than through $round->getImages().
        // Reading that collection loads the rows into the entity manager,
        // and the database — not Doctrine — is what cascades the delete, so
        // they would survive the remove() and the next flush would try to
        // re-persist them against a round that is gone.
        $imageCount = (int) $this->em->createQuery(
            'SELECT COUNT(i.id) FROM ' . RoundImage::class . ' i WHERE i.round = :round'
        )->setParameter('round', $round)->getSingleScalarResult();

        $this->em->remove($round);
        $this->em->flush();

        // Anything the database cascaded away must not linger in the
        // identity map when the log below flushes.
        $this->em->clear();

        $this->log->record(
            $actorId === null ? null : $this->em->getRepository(User::class)->find($actorId),
            'round.delete',
            sprintf('Deleted round "%s" and its %d image(s)', $name, $imageCount),
            'Round',
            $id,
            ['images' => $imageCount],
            $request,
            // The round is gone, so its campaign cannot be looked up from it.
            campaignId: $campaignId,
        );

        return Json::write($response, ['ok' => true]);
    }

    /** @param array<string, mixed> $body */
    /** Whether any juror has voted in the round yet. A new round has none. */
    private function hasVotes(Round $round): bool
    {
        if ($round->getId() === null) {
            return false;
        }

        return (int) $this->em->createQuery(
            'SELECT COUNT(v.id) FROM ' . Vote::class . ' v JOIN v.image ri WHERE ri.round = :round'
        )->setParameter('round', $round)->getSingleScalarResult() > 0;
    }

    private function applySettings(Round $round, array $body): void
    {
        // Each round gathers its own Commons category — a campaign such as
        // "WLE 2026 in India" is judged as parallel rounds for Trees and
        // Rivers, so the source belongs here rather than on the campaign.
        if (array_key_exists('sourceType', $body)) {
            $type = SourceType::tryFrom((string) $body['sourceType']);

            if ($type === null || $type === SourceType::PreviousRound) {
                throw DomainException::badRequest('Invalid source type for a round.');
            }

            $round->setSourceType($type);
        }

        if (array_key_exists('sourceCategory', $body)) {
            $round->setSourceCategory(Json::optionalString($body, 'sourceCategory'));
        }

        if (array_key_exists('sourceUrl', $body)) {
            $round->setSourceUrl(Json::optionalString($body, 'sourceUrl'));
        }

        if (array_key_exists('sourceFileList', $body)) {
            $round->setSourceFileList(Json::optionalString($body, 'sourceFileList'));
        }

        if (array_key_exists('details', $body)) {
            $round->setDetails(Json::optionalString($body, 'details'));
        }

        if (array_key_exists('votingDeadline', $body)) {
            $round->setVotingDeadline(Json::date($body, 'votingDeadline'));
        }

        if (array_key_exists('votingMethod', $body)) {
            $method = VotingMethod::tryFrom((string) $body['votingMethod']);

            if ($method === null) {
                throw DomainException::badRequest('Unknown voting method.');
            }

            // A meeting round's method is fixed at creation and never
            // offered as a choice — changing it away would break the
            // discussion/consensus flow the round exists for, and
            // changing another round's method to Meeting would bypass
            // createMeeting()'s setup (jurors carried over, results
            // attached) entirely.
            if ($method !== $round->getVotingMethod()
                && ($method === VotingMethod::Meeting || $round->getVotingMethod() === VotingMethod::Meeting)
            ) {
                throw DomainException::badRequest(
                    'A jury meeting\'s voting method cannot be changed.'
                );
            }

            if ($method !== $round->getVotingMethod() && $this->hasVotes($round)) {
                throw DomainException::badRequest(
                    'Votes have already been cast in this round, so its voting method can no longer '
                    . 'be changed: the scores already recorded would be read on a different scale.'
                );
            }

            $round->setVotingMethod($method);
        }

        if (array_key_exists('maxRating', $body)) {
            $max = Json::int($body, 'maxRating', 5);

            if ($max < 2 || $max > 10) {
                throw DomainException::badRequest('Maximum rating must be between 2 and 10.');
            }

            // Only a rating round reads maxRating, so only there would a
            // change rescale the stars already given.
            if (
                $max !== $round->getMaxRating()
                && $round->getVotingMethod() === VotingMethod::Rating
                && $this->hasVotes($round)
            ) {
                throw DomainException::badRequest(
                    'Votes have already been cast in this round, so its rating scale can no longer '
                    . 'be changed.'
                );
            }

            $round->setMaxRating($max);
        }

        if (array_key_exists('quorum', $body)) {
            $round->setQuorum(Json::int($body, 'quorum', 1));
        }

        if (array_key_exists('showOwnStatistics', $body)) {
            $round->setShowOwnStatistics(Json::bool($body, 'showOwnStatistics'));
        }

        if (!isset($body['fileSettings']) || !is_array($body['fileSettings'])) {
            return;
        }

        $fs = $body['fileSettings'];
        $settings = $round->getFileSettings();

        $settings->setDisqualifyJurors(Json::bool($fs, 'disqualifyJurors', $settings->disqualifiesJurors()));
        $settings->setDisqualifyByResolution(Json::bool($fs, 'disqualifyByResolution', $settings->disqualifiesByResolution()));
        $settings->setDisqualifyByUploadDate(Json::bool($fs, 'disqualifyByUploadDate', $settings->disqualifiesByUploadDate()));
        $settings->setDisqualifyByFileType(Json::bool($fs, 'disqualifyByFileType', $settings->disqualifiesByFileType()));
        $settings->setDisqualifyCoordinators(Json::bool($fs, 'disqualifyCoordinators', $settings->disqualifiesCoordinators()));
        $settings->setDisqualifyMaintainers(Json::bool($fs, 'disqualifyMaintainers', $settings->disqualifiesMaintainers()));
        $settings->setDisqualifyOrganizers(Json::bool($fs, 'disqualifyOrganizers', $settings->disqualifiesOrganizers()));
        $settings->setShowFilename(Json::bool($fs, 'showFilename', $settings->showsFilename()));
        $settings->setShowLink(Json::bool($fs, 'showLink', $settings->showsLink()));
        $settings->setShowResolution(Json::bool($fs, 'showResolution', $settings->showsResolution()));
        $settings->setShowUploader(Json::bool($fs, 'showUploader', $settings->showsUploader()));

        if (array_key_exists('minResolutionPixels', $fs)) {
            $settings->setMinResolutionPixels(
                Json::int($fs, 'minResolutionPixels', $settings->getMinResolutionPixels())
            );
        }

        if (array_key_exists('uploadDateFrom', $fs)) {
            $settings->setUploadDateFrom(Json::date($fs, 'uploadDateFrom'));
        }

        if (array_key_exists('uploadDateTo', $fs)) {
            $settings->setUploadDateTo(Json::date($fs, 'uploadDateTo'));
        }

        if (array_key_exists('allowedFileTypes', $fs)) {
            if (!is_array($fs['allowedFileTypes'])) {
                throw DomainException::badRequest('allowedFileTypes must be a list of file types.');
            }

            $settings->setAllowedFileTypes(array_map('strval', array_values($fs['allowedFileTypes'])));

            // An empty list with the rule on would disqualify every file in
            // the round, which is never what was meant.
            if ($settings->disqualifiesByFileType() && $settings->getAllowedFileTypes() === []) {
                throw DomainException::badRequest('Choose at least one accepted file type.');
            }
        }
    }

    /**
     * Replaces the juror roster when the request carries one.
     *
     * Jurors who already cast votes are deactivated rather than deleted, so
     * removing someone from the panel never destroys their work.
     *
     * @param array<string, mixed> $body
     */
    private function applyJurors(Round $round, array $body, ?User $actor = null): void
    {
        if (!isset($body['jurors']) || !is_array($body['jurors'])) {
            return;
        }

        // Organizers run the campaign's rounds and choose who judges them;
        // the lead and admins can do the same, since both outrank them.
        if ($actor !== null) {
            $this->access->requireOrganizer($actor, $round->getCampaign());
        }

        // Yes/no and rating rounds deal specific images to specific jurors
        // on activation, so changing the panel mid-round would strand or
        // duplicate assignments. Ranking rounds give every juror the whole
        // set, so their panel can be edited freely while they run — which
        // matters, because the people who do the ranking assessment are
        // often decided after the round has started.
        if (
            $round->getState() === RoundState::Active
            && $round->getVotingMethod() !== VotingMethod::RankOrder
        ) {
            throw new DomainException(
                'Pause the round before changing its jurors, '
                . 'or use Replace to swap a single juror.'
            );
        }

        $wanted = [];

        foreach ($body['jurors'] as $username) {
            if (is_string($username) && trim($username) !== '') {
                $wanted[\JuryTool\Domain\Entity\User::canonicaliseUsername($username)] = true;
            }
        }

        $existing = [];

        foreach ($round->getJurors() as $juror) {
            $existing[$juror->getUsername()] = $juror;

            if (!isset($wanted[$juror->getUsername()])) {
                $hasVotes = (int) $this->em->createQuery(
                    'SELECT COUNT(v.id) FROM ' . \JuryTool\Domain\Entity\Vote::class . ' v WHERE v.juror = :juror'
                )->setParameter('juror', $juror)->getSingleScalarResult() > 0;

                if ($hasVotes) {
                    $juror->setActive(false);
                } else {
                    $round->removeJuror($juror);
                    $this->em->remove($juror);
                }
            } else {
                $juror->setActive(true);
            }
        }

        foreach (array_keys($wanted) as $username) {
            if (!isset($existing[$username])) {
                $this->em->persist(new RoundJuror($round, $username));
            }
        }

        $this->em->flush();
    }

    private function find(string|int $id): Round
    {
        $round = $this->em->getRepository(Round::class)->find((int) $id);

        if ($round === null) {
            throw DomainException::notFound('Round');
        }

        return $round;
    }
}
