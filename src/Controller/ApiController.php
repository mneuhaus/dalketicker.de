<?php

declare(strict_types=1);

namespace App\Controller;

use App\Api\EventNormalizer;
use App\Repository\CategoryRepository;
use App\Repository\EventRepository;
use App\Search\EventFilter;
use App\Service\RegionContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public, read-only JSON API (documented for humans at /api). No key, CORS
 * open: the same events the site shows, under the same visibility and
 * facts-only rules ({@see EventNormalizer}). The region comes from the host,
 * like everywhere else.
 *
 * Stateless on purpose — no session, so responses stay publicly cacheable.
 * Errors are answered as JSON right here instead of through exceptions, which
 * would render the HTML error page.
 */
#[Route('/api/v1', methods: ['GET'])]
final class ApiController extends AbstractController
{
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 100;
    /** Keeps the OFFSET far away from integer overflow; nobody pages this deep. */
    private const MAX_PAGE = 10000;
    /** Imports only run every three hours; five minutes absorbs polling clients. */
    private const CACHE_SECONDS = 300;

    public function __construct(
        private readonly EventRepository $events,
        private readonly CategoryRepository $categories,
        private readonly RegionContext $regions,
        private readonly EventNormalizer $normalizer,
        private readonly RateLimiterFactoryInterface $apiLimiter,
    ) {
    }

    #[Route('/events', name: 'api_events')]
    public function events(Request $request): JsonResponse
    {
        if (($blocked = $this->throttle($request)) !== null) {
            return $blocked;
        }
        if (($message = $this->validateQuery($request)) !== null) {
            return $this->error(Response::HTTP_BAD_REQUEST, $message);
        }

        $filter = $this->publicFilter($request);
        $limit = $request->query->getInt('limit', self::DEFAULT_LIMIT);
        $page = $request->query->getInt('seite', 1);
        $region = $this->regions->current();

        $total = $this->events->countOccurrences($filter, $region);
        $pages = max(1, (int) ceil($total / $limit));
        // A page past the end is a normal way to finish a paging loop: empty
        // list, no query.
        $events = $page <= $pages
            ? $this->events->findOccurrences($filter, $limit, ($page - 1) * $limit, $region)
            : [];

        $params = $filter->toQueryParams() + ($limit !== self::DEFAULT_LIMIT ? ['limit' => $limit] : []);
        $pageUrl = fn (int $p): string => $region->getBaseUrl()
            .$this->generateUrl('api_events', $params + ($p > 1 ? ['seite' => $p] : []));

        return $this->respond([
            'meta' => ['total' => $total, 'page' => $page, 'pages' => $pages, 'limit' => $limit],
            'links' => [
                'self' => $pageUrl($page),
                'prev' => $page > 1 && $page <= $pages + 1 ? $pageUrl($page - 1) : null,
                'next' => $page < $pages ? $pageUrl($page + 1) : null,
            ],
            'data' => array_map($this->normalizer->normalize(...), $events),
        ]);
    }

    #[Route('/events/{id}', name: 'api_event', requirements: ['id' => '\d+'])]
    public function event(Request $request, string $id): JsonResponse
    {
        if (($blocked = $this->throttle($request)) !== null) {
            return $blocked;
        }

        // String route parameter + length guard: an id beyond the integer
        // range would otherwise fail the int cast with an HTML error page.
        $event = strlen($id) <= 9 ? $this->events->findVisible((int) $id, $this->regions->current()) : null;
        if ($event === null) {
            return $this->error(Response::HTTP_NOT_FOUND, 'Event nicht gefunden.');
        }

        return $this->respond(['data' => $this->normalizer->normalize($event)]);
    }

    /** The slugs accepted by the `kategorie[]` filter. */
    #[Route('/categories', name: 'api_categories')]
    public function categories(Request $request): JsonResponse
    {
        if (($blocked = $this->throttle($request)) !== null) {
            return $blocked;
        }

        return $this->respond([
            'data' => array_map($this->normalizer->normalizeCategory(...), $this->categories->findAllOrdered()),
        ]);
    }

    /** The city names accepted by the `ort` filter (only those with visible events). */
    #[Route('/cities', name: 'api_cities')]
    public function cities(Request $request): JsonResponse
    {
        if (($blocked = $this->throttle($request)) !== null) {
            return $blocked;
        }

        return $this->respond(['data' => $this->events->findUsedCities($this->regions->current())]);
    }

    /** Anything else below /api/v1 → a JSON 404 instead of the HTML error page. */
    #[Route('/{path}', name: 'api_not_found', requirements: ['path' => '.*'], priority: -10)]
    public function notFound(): JsonResponse
    {
        return $this->error(Response::HTTP_NOT_FOUND, 'Unbekannter Endpunkt. Dokumentation: /api');
    }

    /**
     * The site's listing filter minus "Meine Events" (a browser-local
     * bookmark list, meaningless for API clients).
     */
    private function publicFilter(Request $request): EventFilter
    {
        $requested = EventFilter::fromRequest($request);

        return new EventFilter(
            q: $requested->q,
            categorySlugs: $requested->categorySlugs,
            city: $requested->city,
            period: $requested->period,
            from: $requested->from,
            to: $requested->to,
            course: $requested->course,
        );
    }

    /**
     * The site forgives a malformed filter value by ignoring it; an API
     * client is better served by being told — otherwise a typo in `von`
     * silently returns the unfiltered list. Returns the complaint, or null.
     */
    private function validateQuery(Request $request): ?string
    {
        $query = $request->query;
        foreach (['q', 'ort', 'von', 'bis', 'zeitraum', 'kurse', 'limit', 'seite', 'meine', 'ids'] as $name) {
            if (\is_array($query->all()[$name] ?? null)) {
                return sprintf('Parameter "%s" darf nur einmal vorkommen.', $name);
            }
        }
        foreach (['von', 'bis'] as $name) {
            $value = (string) $query->get($name, '');
            $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
            if ($value !== '' && !$valid) {
                return sprintf('Parameter "%s" erwartet ein Datum im Format JJJJ-MM-TT.', $name);
            }
        }
        if ($query->get('von', '') !== '' && $query->get('bis', '') !== '' && $query->get('von') > $query->get('bis')) {
            return 'Parameter "von" liegt nach "bis".';
        }
        if (!\in_array($query->get('zeitraum', ''), ['', ...array_keys(EventFilter::PERIODS)], true)) {
            return 'Parameter "zeitraum" erwartet einen von: '.implode(', ', array_keys(EventFilter::PERIODS)).'.';
        }
        if (!\in_array($query->get('kurse', ''), ['', 'only', 'hide'], true)) {
            return 'Parameter "kurse" erwartet "only" oder "hide".';
        }
        if (!$this->isIntBetween($query->get('limit', '1'), 1, self::MAX_LIMIT)) {
            return sprintf('Parameter "limit" erwartet eine Zahl von 1 bis %d.', self::MAX_LIMIT);
        }
        if (!$this->isIntBetween($query->get('seite', '1'), 1, self::MAX_PAGE)) {
            return sprintf('Parameter "seite" erwartet eine Zahl von 1 bis %d.', self::MAX_PAGE);
        }

        return null;
    }

    private function isIntBetween(mixed $value, int $min, int $max): bool
    {
        return \is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1 && (int) $value >= $min && (int) $value <= $max;
    }

    /**
     * Per-IP brake (config: framework.rate_limiter.api). Hashed key: the
     * limiter store must not hold raw IPs.
     */
    private function throttle(Request $request): ?JsonResponse
    {
        $limit = $this->apiLimiter->create(sha1(($request->getClientIp() ?? '').'|api'))->consume();
        if ($limit->isAccepted()) {
            return null;
        }

        $response = $this->error(Response::HTTP_TOO_MANY_REQUESTS, 'Zu viele Anfragen, bitte kurz warten.');
        $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

        return $response;
    }

    private function error(int $status, string $message): JsonResponse
    {
        return $this->respond(['error' => ['status' => $status, 'message' => $message]], $status);
    }

    /**
     * Readable JSON (umlauts and slashes unescaped), open CORS and — for
     * successful answers — public caching.
     *
     * @param array<string, mixed> $data
     */
    private function respond(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->setEncodingOptions(\JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_HEX_AMP);
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('X-Robots-Tag', 'noindex');
        if ($status === Response::HTTP_OK) {
            $response->setPublic();
            $response->setMaxAge(self::CACHE_SECONDS);
            $response->setSharedMaxAge(self::CACHE_SECONDS);
        }

        return $response;
    }
}
