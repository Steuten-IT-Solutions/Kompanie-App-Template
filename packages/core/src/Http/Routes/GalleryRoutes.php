<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http\Routes;

use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Http\Route;
use KompanieApp\Core\I18n\I18n;

/** Routen der API (Galerie und News), Teil von Http\Api. */
trait GalleryRoutes
{
    /** @return list<Route> */
    private function galleryRoutes(): array
    {
        $a = $this->app;
        $denyView = static fn (): string => I18n::t('Diesen Bereich darfst du nicht sehen.');
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');

        return [
            // Galerie
            // Öffentliche Alben mit view_gallery, interne Bilder mit view_gallery_internal (dann auch die öffentlichen Alben).
            new Route('GET', '/gallery', [Cap::ViewGallery, Cap::ViewGalleryInternal], fn () => ['years' => $a->gallery()->overview($this->can(Cap::ViewGalleryInternal))], 'gallery', $denyView),
            new Route('GET', '/gallery/{id}', [Cap::ViewGallery, Cap::ViewGalleryInternal], fn (Request $r) => $a->gallery()->album($r->id(), $this->can(Cap::ViewGalleryInternal))
                ?? throw ApiError::notFound(I18n::t('Album nicht gefunden.')), 'gallery', $denyView),
            // Einreichungen (Issue #286): einreichen und eigene sehen mit submit_gallery, sehen mit view_submissions, prüfen mit review_gallery
            new Route('GET', '/gallery/submissions', Cap::SubmitGallery, fn () => $a->gallerySubmissions()->own($this->user()), 'gallery'),
            new Route('POST', '/gallery/submissions', Cap::SubmitGallery, fn (Request $r) => Response::created($a->gallerySubmissions()->submit($this->user(), $r->input('album_id'), $r->input('file'), $r->input('consent'))), 'gallery'),
            new Route('DELETE', '/gallery/submissions/{id}', Cap::SubmitGallery, function (Request $r) use ($a) {
                $a->gallerySubmissions()->withdraw($this->user(), $r->id());
                return ['deleted' => true];
            }, 'gallery'),
            // Videos in Stücken hochladen (Issue #350): ins Album (manage_gallery) oder als Einreichung (submit_gallery)
            new Route('POST', '/gallery/video-uploads', [Cap::ManageSettings, Cap::ManageGallery, Cap::SubmitGallery], fn (Request $r) => Response::created(
                $a->videoUploads()->start($this->user(), $r->body, $this->can(Cap::ManageSettings) || $this->can(Cap::ManageGallery), $this->can(Cap::SubmitGallery)),
            ), 'gallery'),
            new Route('POST', '/gallery/video-uploads/chunk', [Cap::ManageSettings, Cap::ManageGallery, Cap::SubmitGallery], fn (Request $r) => $a->videoUploads()->chunk($this->user(), $r->input('upload'), $r->input('offset'), $r->input('data')), 'gallery'),
            new Route('POST', '/gallery/video-uploads/finish', [Cap::ManageSettings, Cap::ManageGallery, Cap::SubmitGallery], fn (Request $r) => Response::created($a->videoUploads()->finish($this->user(), $r->body)), 'gallery'),
            new Route('POST', '/gallery/video-uploads/cancel', [Cap::ManageSettings, Cap::ManageGallery, Cap::SubmitGallery], function (Request $r) use ($a) {
                $a->videoUploads()->cancel($this->user(), $r->input('upload'));
                return ['cancelled' => true];
            }, 'gallery'),
            // Hochgeladene Bilder und Videos nachträglich intern oder öffentlich stellen (Alben, Prüfen, Großansicht)
            new Route('PATCH', '/gallery/photos/{id}', [Cap::ManageSettings, Cap::ManageGallery, Cap::ReviewGallery], fn (Request $r) => $a->galleryUploads()->setIntern($r->id(), $r->input('intern')), 'gallery'),
            // Hochgeladene Bilder und Videos verschieben oder löschen, mehrere auf einmal (manage_gallery)
            new Route('GET', '/gallery/albums', [Cap::ManageSettings, Cap::ManageGallery], fn () => ['albums' => array_map(
                static fn (array $al): array => ['id' => $al['id'], 'title' => $al['title'], 'year' => $al['year'], 'source' => $al['source']],
                $a->galleryUploads()->albums(),
            )], 'gallery'),
            // Titelbild eines Albums für die Übersicht wählen (null: automatisch)
            new Route('PUT', '/gallery/albums/{id}/cover', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->setCover($r->id(), $r->input('photo_id')), 'gallery'),
            new Route('POST', '/gallery/photos/move', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->movePhotos($r->input('ids'), $r->input('album_id')), 'gallery'),
            new Route('POST', '/gallery/photos/delete', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->deletePhotos($r->input('ids'), $this->user()), 'gallery'),
            new Route('GET', '/gallery/review', Cap::ViewSubmissions, fn () => $a->gallerySubmissions()->review(), 'gallery'),
            new Route('POST', '/gallery/review/{id}/approve', Cap::ReviewGallery, fn (Request $r) => $a->gallerySubmissions()->approve($this->user(), $r->id(), Input::bool($r->input('intern'))), 'gallery'),
            new Route('POST', '/gallery/review/{id}/reject', Cap::ReviewGallery, fn (Request $r) => $a->gallerySubmissions()->reject($this->user(), $r->id(), $r->input('reason')), 'gallery'),
            new Route('POST', '/gallery/review/{id}/remove', Cap::ReviewGallery, function (Request $r) use ($a) {
                $a->gallerySubmissions()->remove($this->user(), $r->id(), $r->input('reason'));
                return ['removed' => true];
            }, 'gallery'),

            // Neuigkeiten aus der eingestellten Quelle (NewsService); mit der Quelle „app“ schreibt manage_news sie in der App.
            new Route('GET', '/news', Cap::ViewNews, function (Request $r) use ($a) {
                $page = max(1, (int) ($r->query['page'] ?? 1));
                $result = $a->newsService()->page($page, self::NEWS_PER_PAGE);
                return new Response($result['items'], 200, ['X-Total-Pages' => (string) $result['totalPages']]);
            }, 'news', $denyView),
            new Route('GET', '/news/{key}', Cap::ViewNews, fn (Request $r) => $a->newsService()->item((string) $r->params['key'], $a->authContext->currentUser(), $r->queryFlag('source')), 'news', $denyView),
            new Route('POST', '/news', Cap::ManageNews, function (Request $r) use ($a) {
                $item = $a->newsService()->create((array) $r->body, $this->user());
                $this->notify(static fn () => $a->pushTriggers()->checkNews());
                return Response::created($item);
            }, 'news', $denyRights),
            new Route('PATCH', '/news/{id}', Cap::ManageNews, fn (Request $r) => $a->newsService()->update($r->id(), (array) $r->body, $this->user()), 'news', $denyRights),
            new Route('DELETE', '/news/{id}', Cap::ManageNews, function (Request $r) use ($a) {
                $a->newsService()->delete($r->id());
                return ['deleted' => true];
            }, 'news', $denyRights),
        ];
    }
}
