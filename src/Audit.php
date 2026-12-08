<?php

namespace Rllngr\KirbyVisibilizer;

use Kirby\Cms\App;
use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Cms\Site;
use Kirby\Toolkit\Str;
use Kirby\Uuid\Uuid;

/**
 * Données de la vue SEO du Panel : pages, images et liens, avec un statut ok / warn / error
 * et la liste des problèmes de chacun (clés traduites côté Panel).
 */
class Audit
{
    // Longueurs, en caractères (titre complet, tel qu'il sort dans <title>)
    public const TITLE       = ['min' => 15, 'ideal' => 30, 'max' => 60, 'limit' => 70];
    public const DESCRIPTION = ['min' => 30, 'ideal' => 70, 'max' => 160, 'limit' => 200];
    public const HEAVY_IMAGE = 1024 * 1024;
    // Poids des cartes dans la note globale
    public const WEIGHTS = ['titles' => 30, 'descriptions' => 30, 'alts' => 20, 'links' => 20];

    protected App $kirby;
    protected ?Pages $pages = null;

    public function __construct(App $kirby)
    {
        $this->kirby = $kirby;
    }

    /**
     * Pages auditées : celles dont le blueprint a les champs SEO du plugin
     * (exclut les pages techniques, ex. les dossiers de vignettes), sinon toutes sauf la page d'erreur.
     */
    public function pages(): Pages
    {
        if ($this->pages) return $this->pages;

        $all     = $this->kirby->site()->index()->filter(fn (Page $p) => !$p->isErrorPage());
        $exclude = $this->kirby->option('rllngr.kirby-visibilizer.panel.exclude', []);
        $all     = $all->filter(fn (Page $p) =>
            !in_array($p->intendedTemplate()->name(), $exclude['templates'] ?? [], true)
            && !in_array($p->id(), $exclude['pages'] ?? [], true)
        );

        $withFields = $all->filter(fn (Page $p) => $p->blueprint()->field('seo_title') !== null);

        return $this->pages = $withFields->count() ? $withFields : $all;
    }

    // -------------------------------------------------------------------------
    // Pages
    // -------------------------------------------------------------------------

    public function pageReport(): array
    {
        $rows = [];

        foreach ($this->pages() as $page) {
            $meta    = new Meta($this->kirby, $page);
            $sources = $meta->sources();
            $image   = $meta->ogImageFile();

            $rows[] = [
                'id'          => $page->id(),
                'title'       => $page->title()->value(),
                'path'        => '/' . $page->uri(),
                'url'         => Url::page($page),
                'panel'       => $page->panel()->url(),
                'status'      => $page->status(),
                'metaTitle'   => ['value' => $meta->title(), 'source' => $sources['title'], 'field' => $sources['titleField']],
                'description' => ['value' => $meta->description(), 'source' => $sources['description'], 'field' => $sources['descriptionField']],
                'image'       => $image ? ['thumb' => $this->thumb($image), 'source' => $sources['image'], 'field' => $sources['imageField']] : null,
                'robots'      => $meta->robots(),
                'indexable'   => !str_contains($meta->robots(), 'noindex'),
            ];
        }

        // Doublons (même titre / même description personnalisée sur plusieurs pages)
        $titles = array_count_values(array_map(fn ($r) => Str::lower($r['metaTitle']['value']), $rows));
        $descs  = array_count_values(array_map(
            fn ($r) => $r['description']['source'] === 'custom' ? Str::lower($r['description']['value']) : '',
            $rows
        ));

        foreach ($rows as &$row) {
            $row['checks'] = [
                'title'       => $this->checkTitle($row, $titles),
                'description' => $this->checkDescription($row, $descs),
                'image'       => $this->checkImage($row),
            ];
            $row['level'] = $this->worst(array_column($row['checks'], 'level'));
        }

        return $rows;
    }

    /**
     * Chaque problème a son niveau ; `fallback` = il ne vient que d'une valeur de repli
     * (la vue peut alors l'ignorer pour juger le résultat tel qu'il sort dans le <head>).
     */
    protected function checkTitle(array $row, array $counts): array
    {
        $value  = $row['metaTitle']['value'];
        $source = $row['metaTitle']['source'];
        $length = Str::length($value);
        $issues = [];

        if (($counts[Str::lower($value)] ?? 0) > 1) {
            $issues[] = ['key' => 'title_duplicate', 'level' => 'error', 'data' => ['count' => $counts[Str::lower($value)] - 1]];
        }

        $data = ['length' => $length, 'min' => self::TITLE['ideal'], 'max' => self::TITLE['max']];

        if ($length > self::TITLE['limit']) {
            $issues[] = ['key' => 'title_long', 'level' => 'error', 'data' => $data];
        } elseif ($length < self::TITLE['min']) {
            $issues[] = ['key' => 'title_short', 'level' => 'error', 'data' => $data];
        } elseif ($length > self::TITLE['max']) {
            $issues[] = ['key' => 'title_longish', 'level' => 'warn', 'data' => $data];
        } elseif ($length < self::TITLE['ideal']) {
            $issues[] = ['key' => 'title_shortish', 'level' => 'warn', 'data' => $data];
        }

        if ($source !== 'custom') {
            $issues[] = ['key' => 'title_' . $source, 'level' => 'warn', 'fallback' => true, 'data' => ['field' => $row['metaTitle']['field']]];
        }

        return $this->check($issues, $length);
    }

    protected function checkDescription(array $row, array $counts): array
    {
        $value  = $row['description']['value'];
        $source = $row['description']['source'];
        $length = Str::length($value);

        if ($source === 'none') {
            return $this->check([['key' => 'desc_missing', 'level' => 'error']], 0);
        }

        $issues = [];

        if ($source !== 'custom') {
            $issues[] = ['key' => 'desc_' . $source, 'level' => 'warn', 'fallback' => true, 'data' => ['field' => $row['description']['field']]];
        } elseif (($counts[Str::lower($value)] ?? 0) > 1) {
            $issues[] = ['key' => 'desc_duplicate', 'level' => 'error', 'data' => ['count' => $counts[Str::lower($value)] - 1]];
        }

        $data = ['length' => $length, 'min' => self::DESCRIPTION['ideal'], 'max' => self::DESCRIPTION['max']];

        if ($length > self::DESCRIPTION['limit']) {
            $issues[] = ['key' => 'desc_long', 'level' => 'error', 'data' => $data];
        } elseif ($length < self::DESCRIPTION['min']) {
            $issues[] = ['key' => 'desc_short', 'level' => 'error', 'data' => $data];
        } elseif ($length > self::DESCRIPTION['max']) {
            $issues[] = ['key' => 'desc_longish', 'level' => 'warn', 'data' => $data];
        } elseif ($length < self::DESCRIPTION['ideal']) {
            $issues[] = ['key' => 'desc_shortish', 'level' => 'warn', 'data' => $data];
        }

        return $this->check($issues, $length);
    }

    protected function checkImage(array $row): array
    {
        if (!$row['image']) {
            return $this->check([['key' => 'image_missing', 'level' => 'warn']], 0);
        }

        $source = $row['image']['source'];
        $issues = $source === 'custom' ? [] : [['key' => 'image_' . $source, 'level' => 'warn', 'fallback' => true, 'data' => ['field' => $row['image']['field']]]];

        return $this->check($issues, 0);
    }

    protected function check(array $issues, int $length): array
    {
        return ['level' => $this->worst(array_column($issues, 'level')), 'issues' => $issues, 'length' => $length];
    }

    // -------------------------------------------------------------------------
    // Images
    // -------------------------------------------------------------------------

    /** Images du site et des pages auditées */
    public function images()
    {
        $files = $this->kirby->site()->images();
        foreach ($this->pages() as $page) {
            $files = $files->add($page->images());
        }
        return $files;
    }

    public function imageReport(bool $thumbs = true): array
    {
        $rows = [];
        foreach ($this->images() as $file) {
            $rows[] = $this->imageRow($file, $thumbs);
        }
        return $rows;
    }

    /** Clé de regroupement d'une image : l'id de sa page, 'site' pour les fichiers du site */
    public static function parentId(File $file): string
    {
        $parent = $file->parent();
        return $parent instanceof Page ? $parent->id() : 'site';
    }

    /** Une image auditée : texte alternatif, poids, page parente (pour le regroupement par page) */
    public function imageRow(File $file, bool $thumbs = true): array
    {
        $alt       = Alt::value($file);
        $generated = $alt === '' ? Alt::generate($file) : '';
        $issues    = [];
        $level     = 'ok';

        if ($alt === '' && $generated !== '') {
            $issues[] = ['key' => 'alt_generated', 'level' => 'warn', 'fallback' => true];
            $level    = 'warn';
        } elseif ($alt === '') {
            $issues[] = ['key' => 'alt_missing', 'level' => 'error'];
            $level    = 'error';
        }

        if ($file->size() > self::HEAVY_IMAGE) {
            $issues[] = ['key' => 'image_heavy', 'level' => 'warn', 'data' => ['size' => $file->niceSize()]];
            $level    = $this->worst([$level, 'warn']);
        }

        $parent = $file->parent();

        return [
            'id'       => $file->id(),
            'filename' => $file->filename(),
            'thumb'    => $thumbs ? $this->thumb($file) : null,
            'url'      => $file->url(),
            'panel'    => $file->panel()->url(),
            'parent'   => [
                'id'    => static::parentId($file),
                'title' => $parent->title()->value(),
                'path'  => $parent instanceof Page ? '/' . $parent->uri() : '/',
                'panel' => $parent->panel()->url(),
            ],
            'alt'      => $alt,
            'generated' => $generated,
            'size'     => $file->size(),
            'niceSize' => $file->niceSize(),
            'width'    => $file->width(),
            'height'   => $file->height(),
            'level'    => $level,
            'issues'   => $issues,
            'altOk'    => $alt !== '',
        ];
    }

    // -------------------------------------------------------------------------
    // Liens
    // -------------------------------------------------------------------------

    /**
     * Liens trouvés dans le contenu (html, markdown, kirbytext, champs lien), dédoublonnés,
     * avec les pages qui les contiennent. Les liens internes sont résolus ici, sans requête HTTP ;
     * les externes reprennent le dernier résultat en cache (null = pas encore vérifié).
     */
    public function linkReport(): array
    {
        $links   = [];
        $models  = $this->pages()->values();
        array_unshift($models, $this->kirby->site());
        // Toutes les langues : un lien peut n'exister que dans une traduction
        $languages = $this->kirby->multilang() ? $this->kirby->languages()->codes() : [null];

        foreach ($models as $model) {
            $from = [
                'id'    => $model instanceof Site ? 'site' : $model->id(),
                'title' => $model->title()->value(),
                'path'  => $model instanceof Site ? '/' : '/' . $model->uri(),
                'panel' => $model->panel()->url(),
            ];
            foreach ($languages as $language) {
                foreach ($model->content($language)->toArray() as $value) {
                    if (!is_string($value) || $value === '') continue;

                    foreach ($this->extractLinks($value) as $href) {
                        $links[$href] ??= ['href' => $href, 'from' => []];
                        $links[$href]['from'][$from['id']] = $from;
                    }
                }
            }
        }

        $checker = new LinkChecker($this->kirby);
        $rows    = [];

        foreach ($links as $link) {
            $result = $this->resolveInternal($link['href']) ?? $checker->cached($link['href']);

            $rows[] = [
                'href'     => $link['href'],
                'label'    => $result['label'] ?? $link['href'],
                'internal' => $result['internal'] ?? false,
                'result'   => $result,
                'from'     => array_values($link['from']),
            ];
        }

        usort($rows, fn ($a, $b) => strcmp($a['label'], $b['label']));

        return $rows;
    }

    public function extractLinks(string $value): array
    {
        $found = [];

        // href="…" (y compris échappé dans le JSON des blocs : href=\"…\")
        preg_match_all('#href=\\\\?["\']([^"\'\\\\]+)#i', $value, $m);
        array_push($found, ...$m[1]);

        // [texte](url) markdown
        preg_match_all('#\]\(([^)\s]+)\)#', $value, $m);
        array_push($found, ...$m[1]);

        // (link: url …) kirbytext
        preg_match_all('#\(link:\s*([^\s)]+)#i', $value, $m);
        array_push($found, ...$m[1]);

        // URL nue (texte, champs url, structures)
        preg_match_all('#https?://[^\s"\'<>()\[\]\\\\]+#i', $value, $m);
        array_push($found, ...$m[0]);

        // Champ lien qui ne contient qu'un page:// ou file://
        if (preg_match('#^(page|file)://[\w-]+$#', trim($value))) {
            $found[] = trim($value);
        }

        $found = array_map(fn ($href) => rtrim(html_entity_decode($href), '.,;:'), $found);

        return array_values(array_unique(array_filter($found, function ($href) {
            if ($href === '' || $href[0] === '#') return false;
            return !preg_match('#^(mailto|tel|javascript|data|sms):#i', $href);
        })));
    }

    /**
     * Statut d'un lien interne, ou null s'il est externe.
     */
    public function resolveInternal(string $href): ?array
    {
        // page://… / file://…
        if (preg_match('#^(page|file)://#', $href)) {
            $model = Uuid::from($href)?->model();

            if (!$model) {
                return ['internal' => true, 'label' => $href, 'level' => 'error', 'code' => 404, 'key' => 'link_uuid'];
            }

            $label = $model instanceof File ? $model->url() : '/' . $model->uri();
            return $this->pageStatus($model, $label);
        }

        $url  = parse_url($href);

        if ($url === false) {
            return ['internal' => true, 'label' => $href, 'level' => 'error', 'code' => 0, 'key' => 'link_invalid'];
        }

        // Le site lui-même : l'adresse de Kirby ou, en headless, celle du front (siteUrl)
        $isAbsolute = isset($url['host']);
        $site       = null;
        foreach (Url::hosts() as $host) {
            if (!$isAbsolute || (strtolower($url['host']) === $host['host'] && ($url['port'] ?? null) === $host['port'])) {
                $site = $host;
                break;
            }
        }

        if ($isAbsolute && !$site) return null;
        if (isset($url['scheme']) && !$isAbsolute) return null; // autre protocole

        // Chemin relatif à la racine du site (sous-dossier éventuel)
        $base = $site['path'] ?? '';
        $path = $url['path'] ?? '/';
        if ($base && str_starts_with($path, $base)) $path = substr($path, strlen($base));
        $path  = trim($path, '/');
        $label = '/' . $path;

        if ($path === '') {
            return ['internal' => true, 'label' => '/', 'level' => 'ok', 'code' => 200];
        }

        if ($page = $this->kirby->page($path) ?? $this->kirby->site()->find($path)) {
            return $this->pageStatus($page, $label);
        }

        // Fichiers statiques (assets, media) et routes du plugin
        if (is_file($this->kirby->root('index') . '/' . $path) || in_array($path, ['sitemap.xml', 'robots.txt', 'llms.txt', 'llms-full.txt', 'llms-sitemap.xml'], true)) {
            return ['internal' => true, 'label' => $label, 'level' => 'ok', 'code' => 200];
        }

        if (str_starts_with($path, 'media/')) {
            return ['internal' => true, 'label' => $label, 'level' => 'warn', 'code' => null, 'key' => 'link_media'];
        }

        return ['internal' => true, 'label' => $label, 'level' => 'error', 'code' => 404, 'key' => 'link_notfound'];
    }

    protected function pageStatus(Page|File $model, string $label): array
    {
        if ($model instanceof Page && $model->isDraft()) {
            return ['internal' => true, 'label' => $label, 'level' => 'error', 'code' => 404, 'key' => 'link_draft'];
        }

        return ['internal' => true, 'label' => $label, 'level' => 'ok', 'code' => 200];
    }

    // -------------------------------------------------------------------------
    // Note
    // -------------------------------------------------------------------------

    /**
     * Mêmes règles que les cartes de la vue SEO (src/panel.js), réglage « compter les valeurs par défaut » activé :
     * les valeurs de repli ne pèsent pas, et un lien externe pas encore vérifié n'est pas jugé.
     * Une carte sans rien à juger sort de la note globale.
     *
     * @param int $checkLinks nombre de liens externes pas encore vérifiés à vérifier maintenant
     */
    public function summary(int $checkLinks = 0): array
    {
        $links = $this->linkReport();

        if ($checkLinks > 0) {
            $pending = array_column(array_filter($links, fn ($l) => $l['result'] === null), 'href');
            $results = (new LinkChecker($this->kirby))->check(array_slice($pending, 0, $checkLinks));
            foreach ($links as &$link) {
                $link['result'] ??= $results[$link['href']] ?? null;
            }
            unset($link);
        }

        $pages  = $this->pageReport();
        $counts = fn (array $issues) => $this->worst(array_column(array_filter($issues, fn ($i) => empty($i['fallback'])), 'level'));
        $levels = [
            'titles'       => array_map(fn ($p) => $counts($p['checks']['title']['issues']), $pages),
            'descriptions' => array_map(fn ($p) => $counts($p['checks']['description']['issues']), $pages),
            'alts'         => array_map(fn ($i) => $counts(array_filter($i['issues'], fn ($x) => str_starts_with($x['key'], 'alt_'))), $this->imageReport(false)),
            'links'        => array_map(fn ($l) => $l['result']['level'] ?? null, $links),
        ];

        $cards = [];
        $total = 0;
        $weight = 0;
        $toFix = 0;

        foreach ($levels as $key => $list) {
            $tally = array_count_values(array_filter($list));
            $card  = ['ok' => $tally['ok'] ?? 0, 'warn' => $tally['warn'] ?? 0, 'error' => $tally['error'] ?? 0];
            $done  = array_sum($card);
            $card['pending'] = count($list) - $done;
            $card['score']   = $done ? (int) round(($card['ok'] + $card['warn'] * 0.5) / $done * 100) : null;
            $cards[$key] = $card;
            $toFix += $card['error'];

            if ($card['score'] !== null) {
                $total  += $card['score'] * self::WEIGHTS[$key];
                $weight += self::WEIGHTS[$key];
            }
        }

        return ['score' => $weight ? (int) round($total / $weight) : null, 'toFix' => $toFix, 'cards' => $cards];
    }

    // -------------------------------------------------------------------------

    protected function thumb(File $file): ?string
    {
        if (!$file->isResizable()) return $file->type() === 'image' ? $file->url() : null;
        return $file->thumb(['width' => 240, 'height' => 160, 'crop' => true])->url();
    }

    protected function worst(array $levels): string
    {
        return match (true) {
            in_array('error', $levels, true) => 'error',
            in_array('warn', $levels, true)  => 'warn',
            default                          => 'ok',
        };
    }
}
