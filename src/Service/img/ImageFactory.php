<?php

namespace App\Service\Img;

use App\Repository\GameRepository;
use Exception;

class ImageFactory
{
    public function __construct(
        private readonly GameRepository $repo,
        private readonly ImageGenerator $serviceGenerate,
        private readonly ImageRender $serviceHydrate
    ) {}

    public function createAnnouncments(array $gamesCode, bool $isResult): array
    {
        $games = $this->repo->findAllCodeRencsOrdered($gamesCode);

        if (empty($games)) {
            throw new Exception('Aucun match correspondant aux codes transmis');
        }

        //Pour les résultats, on ne garde que les matchs affichables (joués ou forfait).
        //Sinon un jour sans aucun match joué afficherait son étiquette avec un tableau vide
        if ($isResult) {
            $games = array_filter($games, fn($g) => $g->getEtat() === 'JOUE' || $g->getForfait());

            if (empty($games)) {
                return [];
            }
        }

        $saturdayGames = array_values(array_filter($games, fn($g) => $g->gameWeekDay() === 'saturday'));
        $sundayGames = array_values(array_filter($games, fn($g) => $g->gameWeekDay() === 'sunday'));

        if ($this->serviceHydrate->fitsOnOneImage(count($saturdayGames), count($sundayGames))) {
            return [$this->generateOneAnnouncment($saturdayGames, $sundayGames, $isResult)];
        }

        return $this->generateMultipleAnnouncment($saturdayGames, $sundayGames, $isResult);
    }

    //Si tous les matchs tiennent dans une image on utilise cette fonction
    private function generateOneAnnouncment(array $saturday, array $sunday, bool $isResult): string
    {
        $canvas = $this->serviceGenerate->loadBackground($isResult);
        $this->serviceHydrate->drawGames($canvas, $saturday, $sunday, $isResult);
        return $this->serviceGenerate->saveAnnouncement($canvas, $isResult);
    }

    //Sinon on crée une image par jour (samedi puis dimanche) pour garder des annonces lisibles.
    //Si un jour dépasse à lui seul la capacité d'une image, il est découpé en plusieurs images.
    private function generateMultipleAnnouncment(array $saturday, array $sunday, bool $isResult): array
    {
        $images = [];
        $maxRows = $this->serviceHydrate->maxRowsForOneDay();

        foreach (array_chunk($saturday, $maxRows) as $chunk) {
            $images[] = $this->generateOneAnnouncment($chunk, [], $isResult);
        }

        foreach (array_chunk($sunday, $maxRows) as $chunk) {
            $images[] = $this->generateOneAnnouncment([], $chunk, $isResult);
        }

        return $images;
    }
}
