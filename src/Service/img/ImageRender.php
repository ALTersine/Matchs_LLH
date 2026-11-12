<?php

namespace App\Service\Img;

use App\Entity\Game;
use Exception;
use GdImage;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;

class ImageRender
{
    private const int ROW_HEIGHT    = 50;

    //Les jours s'enchaînent verticalement : le header du 1er jour est fixe,
    //celui du jour suivant est placé juste après la dernière ligne du jour précédent
    private const int HEADER_X          = 926;
    private const int FIRST_HEADER_Y    = 255;
    private const int HEADER_TO_ROW     = 59;  //distance entre le haut d'un header et sa 1ère ligne
    private const int DAY_GAP           = 5;   //espace entre la dernière ligne d'un jour et le header suivant
    private const int BOTTOM_LIMIT_Y    = 1060; //bas maximum de la dernière ligne (image de 1080px)

    private const int COL1_CENTER_X = 107;
    private const int COL2_START_X  = 135;
    private const int COL2_END_X    = 514;
    private const int COL3_START_X  = 520;
    private const int COL3_END_X    = 604;
    private const int COL4_START_X  = 610;
    private const int COL4_END_X    = 968;

    private const int FONT_SIZE     = 16;
    private const int ICON_SIZE     = 45;

    private string $font = '';

    public function __construct(
        private readonly ContainerBagInterface $container
    ) {
        $this->font = $this->getFont();
    }

    /** Méthode principale qui va créer les les tableaux des matchs */
    public function drawGames(GdImage $canvas, array $saturdayGames, array $sundayGames, bool $isResult): void
    {
        $headerY = self::FIRST_HEADER_Y;

        foreach (['saturday' => $saturdayGames, 'sunday' => $sundayGames] as $day => $games) {
            if (empty($games)) {
                continue;
            }

            //Réalisation du header
            $this->drawHeader($canvas, self::HEADER_X, $headerY, $day);
            $y = $headerY + self::HEADER_TO_ROW;

            foreach ($games as $game) {
                //Réalisation de la ligne de match
                $this->drawRow($canvas, $y, $game, $isResult);
                $y += self::ROW_HEIGHT;
            }

            //Le jour suivant commence à la suite
            $headerY = $y + self::DAY_GAP;
        }
    }

    /** Capacité d'une image : nombre maximum de lignes quand un seul jour est affiché */
    public function maxRowsForOneDay(): int
    {
        $available = self::BOTTOM_LIMIT_Y - (self::FIRST_HEADER_Y + self::HEADER_TO_ROW);
        return intdiv($available, self::ROW_HEIGHT);
    }

    /** Est-ce que samedi + dimanche tiennent ensemble sur une seule image ?
     *  Quand les deux jours sont présents, le second header consomme de la place
     */
    public function fitsOnOneImage(int $nbSaturday, int $nbSunday): bool
    {
        if ($nbSaturday > 0 && $nbSunday > 0) {
            $available = self::BOTTOM_LIMIT_Y
                - (self::FIRST_HEADER_Y + self::HEADER_TO_ROW)
                - (self::DAY_GAP + self::HEADER_TO_ROW);
            return ($nbSaturday + $nbSunday) <= intdiv($available, self::ROW_HEIGHT);
        }

        return ($nbSaturday + $nbSunday) <= $this->maxRowsForOneDay();
    }

    /**Mes méthodes qui créent la structure du tableau à savoir
     * le header qui dessine soit l'icone soit dimanche soit samedi 
     * les lignes générés soit pour une anonce de match soit pour un résultat
     */

    private function drawHeader(GdImage $canvas, int $x, int $y, string $day): void
    {
        $this->drawIcon($canvas, $day . '.png', $x, $y, centered: true);
    }

    private function drawRow(GdImage $canvas, int $y, Game $game, bool $isResult): void
    {
        //Gestion de l'icone domicile ou extérieure
        $icon = $game->isHosting() ? 'home.png' : 'out.png';
        $iconX = self::COL1_CENTER_X - (int)(self::ICON_SIZE / 2);
        $iconY = $y + (int)((self::ROW_HEIGHT - self::ICON_SIZE) / 2);
        $this->drawIcon($canvas, $icon, $iconX, $iconY, centered: false, size: self::ICON_SIZE);

        if ($isResult) {
            $this->drawGameResult($canvas, $y, $game);
        } else {
            $this->drawGamePreview($canvas, $y, $game);
        }
    }

    /** Méthode dédiée aux lignes des tableaux */
    private function drawGamePreview(GdImage $canvas, int $y, Game $game) : void
    {
        //Info club recevant ou club à domicile
        $clubRec = $this->clubName($game, isRec: true);
        $this->drawGameInfoInRow($canvas, 2, $clubRec, $y);

        //horaire du match
        $horaire = $game->displayHour();
        $this->drawGameInfoInRow($canvas, 3, $horaire, $y, true);

        //Info club extérieur ou club visiteur
        $clubVis = $this->clubName($game, isRec: false);
        $this->drawGameInfoInRow($canvas, 4, $clubVis, $y);
    }

    private function drawGameResult(GdImage $canvas, int $y, Game $game) :void
    {
        //Un forfait n'a pas l'état JOUE mais doit tout de même être affiché
        if ($game->getEtat() !== 'JOUE' && !$game->getForfait()) {
            return;
        }

        $winner = $game->winner();
        $clubRec = $this->clubName($game, isRec: true);
        $clubVis = $this->clubName($game, isRec: false);

        if ($winner === 'match null') {
            $this->drawGameInfoInRow($canvas, 2, $clubRec, $y);
            $score = $this->formatScore($game);
            $this->drawGameInfoInRow($canvas, 3, $score, $y, true);
            $this->drawGameInfoInRow($canvas, 4, $clubVis, $y);
        }else{
            $this->drawGameInfoInRow($canvas, 2, $clubRec, $y, $winner === $game->getClubADomicile());
            $score = $this->formatScore($game);
            $this->drawGameInfoInRow($canvas, 3, $score, $y, true);
            $this->drawGameInfoInRow($canvas, 4, $clubVis, $y, $winner === $game->getClubExterieur());
        }
    }

    /** Les Utils à savoir
     * La création de l'icon
     * La création des infos du matchs dans les lignes du tableau
     * La génération du score pour l'affichage
     * La génération du nom du club et l'outil de truncate s'il est trop long
     * Calcul des alignements justify center et justify end et du Y des lignes
     * Les couleurs et la font
     */

    private function drawIcon(GdImage $canvas, string $name, int $x, int $y, bool $centered, int $size = 0): void
    {
        $iconPath = $this->container->get('app.public_img') . '/' . $name;
        if (!file_exists($iconPath)) {
            throw new Exception('Impossible de récupérer l\'icone : ' . $name);
        }

        $icon = imagecreatefrompng($iconPath);
        $iconW = imagesx($icon);
        $iconH = imagesy($icon);

        if ($size > 0) {
            $destW = $size;
            $destH = $size;
        } else {
            $destW = imagesx($icon);
            $destH = imagesy($icon);
        }

        $destX = $centered ? $x - (int)($destW / 2) : $x;

        imagecopyresampled($canvas, $icon, $destX, $y, 0, 0, $destW, $destH, $iconW, $iconH);
    }

    private function drawGameInfoInRow(GdImage $canvas, int $colNum, string $info, int $y, bool $isyellow = false): void
    {
        $color = $isyellow ? $this->yellow($canvas) : $this->white($canvas);
        $textX = null;
        $textY = $this->getTextY($y);
        $font = $this->font;

        switch ($colNum) {
            case 2:
                $textX = $this->getJustifyEndX($info, self::COL2_END_X, $font);
                break;
            case 3:
                $textX = $this->getCenterX($info, self::COL3_START_X, self::COL3_END_X, $font);
                break;
            case 4:
                $textX = self::COL4_START_X;
                break;
            default:
                throw new Exception('Erreur à la transmission du numéro de colonne de ' . $info);
        }

        imagettftext(
            $canvas,
            self::FONT_SIZE,
            0,
            $textX,
            $textY,
            $color,
            $font,
            $info
        );
    }

    //Util Score
    private function formatScore(Game $game): string
    {
        return $game->getForfait() ? 'Forfait' : $game->displayScoreRec() . ' - ' . $game->displayScoreVis();
    }

    //Utils Nom d'équipe et Truncate
    private function clubName(Game $game, bool $isRec): string
    {
        if ($isRec) {
            return $this->truncateText($game->getClubADomicile(), self::COL2_START_X, self::COL2_END_X);
        } else {
            return $this->truncateText($game->getClubExterieur(), self::COL4_START_X, self::COL4_END_X);
        }
    }

    private function truncateText(string $name, int $startX, int $endX) : string {
        $maxW = $endX - $startX;
        $bbox = imagettfbbox(self::FONT_SIZE, 0, $this->font, $name);

        if (abs($bbox[4] - $bbox[0]) <= $maxW) {
            return $name;
        }

        $nameToLower = mb_convert_case($name,2);
        $nameToLower = str_replace('Handball', 'hb' , $nameToLower);

        while (mb_strlen($nameToLower) > 0) {
            $nameToLower = mb_substr($nameToLower, 0, mb_strlen($nameToLower) - 1);
            $truncated = $nameToLower . '...';
            $bbox = imagettfbbox(self::FONT_SIZE, 0, $this->font, $truncated);

            if (abs($bbox[4] - $bbox[0]) <= $maxW) {
                return $truncated;
            }
        }

        return '...';
    }

    //Utils de calcul X et Y
    private function getJustifyEndX(string $text, int $endX, string $font) : int
    {
        $bbox = imagettfbbox(self::FONT_SIZE, 0, $font, $text);
        return $endX - abs($bbox[4] - $bbox[0]);
    }

    private function getCenterX(string $text, int $startX, int $endX, string $font) : int
    {
        $bbox = imagettfbbox(self::FONT_SIZE, 0, $font, $text);
        $textW = abs($bbox[4] - $bbox[0]);
        $zoneW = $endX - $startX;

        return $startX + (int)(($zoneW - $textW) / 2);
    }

    private function getTextY(int $y): int
    {
        return $y + (int)(self::ROW_HEIGHT / 2) + (int)(self::FONT_SIZE / 2);
    }

    //Utils couleurs et font
    private function white(GdImage $canvas): int
    {
        return imagecolorallocate($canvas, 255, 255, 255);
    }

    private function yellow(GdImage $canvas): int
    {
        return imagecolorallocate($canvas, 252, 213, 0);
    }

    private function getFont() : string {
        return $this->container->get('app.public_font');
    }
}
