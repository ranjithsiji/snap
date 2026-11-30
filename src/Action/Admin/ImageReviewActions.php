<?php

declare(strict_types=1);

namespace JuryTool\Action\Admin;

use Doctrine\ORM\EntityManagerInterface;
use JuryTool\Domain\Entity\ImageFlag;
use JuryTool\Domain\Entity\Round;
use JuryTool\Domain\Entity\RoundImage;
use JuryTool\Domain\Entity\User;
use JuryTool\Middleware\AuthenticationMiddleware;
use JuryTool\Service\AccessControl;
use JuryTool\Service\ActivityLogger;
use JuryTool\Service\ImageReviewService;
use JuryTool\Support\DomainException;
use JuryTool\Support\Json;
use JuryTool\Support\Presenter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * An organizer's review of a round's images: the flags jurors raised, and
 * disqualifying or requalifying an image by hand.
 *
 * Scoped like every other round action — organizing this round's campaign,
 * or leading its project — since the route middleware only knows that the
 * caller organizes something somewhere.
 */
class ImageReviewActions
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessControl $access,
        private readonly ImageReviewService $review,
        private readonly ActivityLogger $log,
    ) {
    }

    /** Images with flags waiting on a decision, each with its flags. */
    public function flagged(Request $request, Response $response, array $args): Response
    {
        $round = $this->round($request, $args['id']);

        return Json::write($response, [
            'images' => array_map(
                static fn (array $group): array => Presenter::imageForAdmin($group['image']) + [
                    'flags' => array_map(
                        static fn (ImageFlag $f): array => [
                            'id' => $f->getId(),
                            'juror' => $f->getJuror()->getUsername(),
                            'reason' => $f->getReason(),
                            'createdAt' => $f->getCreatedAt()->format(\DateTimeInterface::ATOM),
                        ],
                        $group['flags'],
                    ),
                ],
                $this->review->flaggedImages($round),
            ),
        ]);
    }

    public function disqualify(Request $request, Response $response, array $args): Response
    {
        $actor = $this->actor($request);
        $round = $this->round($request, $args['id']);
        $image = $this->image($round, $args['imageId']);

        $reason = Json::requireString(Json::body($request), 'reason');
        $this->review->disqualify($image, $actor, $reason);

        $this->log->record(
            $actor,
            'image.disqualify',
            sprintf('Disqualified %s in round "%s": %s', $image->getTitle(), $round->getName(), $reason),
            'RoundImage',
            $image->getId(),
            ['round' => $round->getId()],
            $request,
        );

        return Json::write($response, ['image' => Presenter::imageForAdmin($image)]);
    }

    public function requalify(Request $request, Response $response, array $args): Response
    {
        $actor = $this->actor($request);
        $round = $this->round($request, $args['id']);
        $image = $this->image($round, $args['imageId']);

        $previous = $image->getDisqualificationReason();
        $this->review->requalify($image, $actor);

        $this->log->record(
            $actor,
            'image.requalify',
            sprintf(
                'Requalified %s in round "%s"%s',
                $image->getTitle(),
                $round->getName(),
                $previous !== null ? sprintf(' (was: %s)', $previous) : '',
            ),
            'RoundImage',
            $image->getId(),
            ['round' => $round->getId()],
            $request,
        );

        return Json::write($response, ['image' => Presenter::imageForAdmin($image)]);
    }

    /** Closes an image's flags without changing whether it is disqualified. */
    public function dismissFlags(Request $request, Response $response, array $args): Response
    {
        $actor = $this->actor($request);
        $round = $this->round($request, $args['id']);
        $image = $this->image($round, $args['imageId']);

        $count = $this->review->dismissFlags($image, $actor);

        if ($count > 0) {
            $this->log->record(
                $actor,
                'image.flags_dismissed',
                sprintf('Dismissed %d flag(s) on %s in round "%s"', $count, $image->getTitle(), $round->getName()),
                'RoundImage',
                $image->getId(),
                ['round' => $round->getId()],
                $request,
            );
        }

        return Json::write($response, ['dismissed' => $count]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->getAttribute(AuthenticationMiddleware::USER_ATTRIBUTE);

        return $actor instanceof User ? $actor : throw DomainException::unauthorized();
    }

    private function round(Request $request, string|int $id): Round
    {
        $round = $this->em->getRepository(Round::class)->find((int) $id);

        if ($round === null) {
            throw DomainException::notFound('Round');
        }

        $this->access->requireRoundAccess($this->actor($request), $round);

        return $round;
    }

    /** The image, refused unless it belongs to this round — the one access was checked for. */
    private function image(Round $round, string|int $id): RoundImage
    {
        $image = $this->em->getRepository(RoundImage::class)->find((int) $id);

        if ($image === null || $image->getRound()->getId() !== $round->getId()) {
            throw DomainException::notFound('Image');
        }

        return $image;
    }
}
