<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\SportProvider;
use App\Repository\SportOfferRepository;
use App\Repository\SportProviderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The sport section's back office: what the weekly check found, waiting for
 * a yes or no. New offers, changed details and offers a provider's page no
 * longer shows all pass through here before a visitor sees them.
 */
#[Route('/admin/sport')]
final class AdminSportController extends AbstractController
{
    public function __construct(
        private readonly SportProviderRepository $providers,
        private readonly SportOfferRepository $offers,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'admin_sport', methods: ['GET'])]
    public function index(): Response
    {
        $review = [];
        foreach ($this->offers->findNeedingReview() as $offer) {
            $review[(int) $offer->getProvider()->getId()][] = $offer;
        }

        return $this->render('admin/sport.html.twig', [
            'providers' => $this->providers->findForAdmin(),
            'review' => $review,
            'counts' => $this->offers->statusCounts(),
            'shared' => $this->offers->sharedSlots(),
        ]);
    }

    #[Route('/angebot/{id}/{decision}', name: 'admin_sport_offer', requirements: ['id' => '\d+', 'decision' => 'accept|reject'], methods: ['POST'])]
    public function decide(int $id, string $decision, Request $request): RedirectResponse
    {
        $offer = $this->offers->find($id);
        if ($offer !== null && $offer->needsReview() && $this->isCsrfTokenValid('sport_offer', (string) $request->request->get('_token'))) {
            $decision === 'accept' ? $offer->accept($this->clock->now()) : $offer->reject($this->clock->now());
            $this->em->flush();
        }

        return $this->redirectToRoute('admin_sport', ['_fragment' => $offer !== null ? 'anbieter-'.$offer->getProvider()->getId() : null]);
    }

    /** Accept everything that waits for one provider: the first reading of a new club in one go. */
    #[Route('/anbieter/{id}/alle', name: 'admin_sport_accept_all', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function acceptAll(int $id, Request $request): RedirectResponse
    {
        $provider = $this->providers->find($id);
        if ($provider instanceof SportProvider && $this->isCsrfTokenValid('sport_accept_all', (string) $request->request->get('_token'))) {
            $now = $this->clock->now();
            $accepted = 0;
            foreach ($this->offers->findForProvider($provider) as $offer) {
                if ($offer->needsReview()) {
                    $offer->accept($now);
                    ++$accepted;
                }
            }
            $this->em->flush();
            $this->addFlash('success', sprintf('%s: %d übernommen.', $provider->getName(), $accepted));
        }

        return $this->redirectToRoute('admin_sport', ['_fragment' => 'anbieter-'.$id]);
    }

    #[Route('/anbieter/{id}/toggle', name: 'admin_sport_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggle(int $id, Request $request): RedirectResponse
    {
        $provider = $this->providers->find($id);
        if ($provider instanceof SportProvider && $this->isCsrfTokenValid('sport_toggle', (string) $request->request->get('_token'))) {
            $provider->setEnabled(!$provider->isEnabled());
            $this->em->flush();
        }

        return $this->redirectToRoute('admin_sport', ['_fragment' => 'anbieter-'.$id]);
    }
}
