<?php

declare(strict_types=1);

namespace Osmium\Services\Vehicles\Controllers;

use Osmium\Core\Config;
use Osmium\Core\Library\OsmiumPDO;
use Osmium\Modules\Admin\Core\AdminController;
use Osmium\Modules\Admin\Services\AdminPages;
use Osmium\Services\Vehicles\Models\Vehicle;
use Osmium\Services\Vehicles\Models\VehicleBin;
use Osmium\Services\Vehicles\Models\VehicleFiles;
use Osmium\Services\Vehicles\Models\VehicleHtml;
use Osmium\Services\Vehicles\Models\VehicleImage;
use Osmium\Services\Vehicles\Models\VehicleOrder;
use Osmium\Services\Vehicles\Models\VehiclePresenter;
use Osmium\Services\Vehicles\Models\VehicleSettings;

/**
 * Vehicles admin - the list, the editor, and the AJAX actions behind them.
 *
 * Every vehicle is also an ordinary pages row at <listing address>/<slug> (title, meta description and url live there),
 * so the page, its sitemap entry and its redirects work like any other page. See VehicleClaim for how the public
 * request finds the vehicle again.
 *
 * Routes:
 *   - index()  → /admin/vehicles/
 *   - add()    → /admin/vehicles/add/
 *   - edit()   → /admin/vehicles/edit/?id=N
 *   - action() → /admin/vehicles/action/      (save, delete, restore, permanently_delete, reorder, upload_image, delete_photo, rotate_photo, reorder_photo, reorder_images)
 */
class VehicleController extends AdminController
{
    private const RECORD_TYPE = 'vehicle';

    public function index(): void
    {
        $model = new Vehicle($this->database());

        $this->data['admin']['isAdmin'] = $this->isAdmin();
        $this->data['admin']['vehicles'] = \array_map($this->formatVehicle(...), $model->listAll());
        $this->data['admin']['recentVehicles'] = \array_map($this->formatRecent(...), $model->listRecent());
        $this->data['admin']['deletedVehicles'] = \array_map($this->formatVehicle(...), $model->listDeleted());
        $this->data['admin']['redirectTargets'] = $this->linkTargets();
        $this->data['admin']['lists'] = require __DIR__ . '/../lists/vehicles.php';

        $this->setView('vehicles/index.phtml');
    }

    public function add(): void
    {
        $this->osmium->clearStashedQuerystring();
        $this->prepareFormData(model: new Vehicle($this->database()), id: 0, row: null);
        $this->setView('vehicles/add.phtml');
    }

    public function edit(): void
    {
        $model = new Vehicle($this->database());

        $id = $this->editedVehicleId();
        $row = $id ? $model->getById($id) : null;
        if (!$row) $this->redirect('vehicles/');

        $this->prepareFormData(model: $model, id: $id, row: $row);
        $this->setView('vehicles/edit.phtml');
    }

    /**
     * The vehicle being edited. Core strips ?id= from the address and keeps it for one read, so a reload (a photo change or
     * upload reloads the page) would lose it and bounce to the vehicles list: the id is remembered in the session instead.
     */
    private function editedVehicleId(): int
    {
        $stashed = (int) $this->osmium->getStashedParam(key: 'id', default: 0); // Core moves query params out of $_GET
        $this->osmium->clearStashedQuerystring();
        if ($stashed > 0) $_SESSION['vehicle_edit_id'] = $stashed;

        return (int) ($_SESSION['vehicle_edit_id'] ?? 0);
    }

    /**
     * @param array<string, mixed>|null $row
     */
    private function prepareFormData(Vehicle $model, int $id, ?array $row): void
    {
        $prefix = VehicleSettings::get()['listingSlug'] . '/';
        $row ??= [];
        $this->data['admin']['vehicle'] = [
            'id' => $id,
            'status' => $row['status'] ?? VehiclePresenter::FOR_SALE,
            'make' => $row['make'] ?? '',
            'model' => $row['model'] ?? '',
            'year' => $row['year'] ?? '',
            'registration' => $row['registration'] ?? '',
            'mileage' => $row['mileage'] ?? '',
            'price' => isset($row['price']) ? (string) (float) $row['price'] : '',
            'engine' => $row['engine'] ?? '',
            'transmission' => $row['transmission'] ?? '',
            'fuel' => $row['fuel'] ?? '',
            'description' => $row['description'] ?? '',
            'features' => VehiclePresenter::decodeList($row['features'] ?? null),
            'specs' => VehiclePresenter::decodeList($row['specs'] ?? null),
            'isPublished' => (bool) ($row['is_published'] ?? true),
            'slug' => isset($row['url']) ? \substr($row['url'], \strlen($prefix)) : '',
            'metaDescription' => $row['meta_description'] ?? '',
        ];
        $this->data['admin']['photos'] = $id ? $this->photoRows((new VehicleImage($this->database()))->listFor($id), $row) : [];
        $this->data['admin']['photoList'] = require __DIR__ . '/../lists/vehicle-photos.php';
        $this->data['admin']['makes'] = $model->makes();
        $this->data['admin']['models'] = $model->models();
        $this->data['admin']['statuses'] = VehiclePresenter::STATUSES;
        $this->data['admin']['urlPrefix'] = $prefix;
        $this->data['admin']['maxUploadSize'] = \Osmium\Modules\Admin\Services\OsmiumAdmin::getMaxUploadSize()['formatted'];
        $this->data['admin']['showSavedMessage'] = $this->consumeSavedFlag();
    }

    /**
     * @param array<int, array<string, mixed>> $images
     * @param array<string, mixed> $vehicle
     * @return list<array<string, mixed>> rows for the Photos list; the first photo is the cover
     */
    private function photoRows(array $images, array $vehicle): array
    {
        $alt = VehiclePresenter::displayName($vehicle);
        $rows = [];
        foreach ($images as $position => $image) {
            $rows[] = [
                'id' => (int) $image['id'],
                'path' => (string) $image['path'],
                'alt' => $alt,
                'viewUrl' => (string) $image['path'],
                'coverBadge' => $position === 0 ? '<span class="badge bg-label-primary">Cover</span>' : '',
            ];
        }

        return $rows;
    }

    private function consumeSavedFlag(): bool
    {
        $wasSaved = isset($_SESSION['vehicle_saved']);
        unset($_SESSION['vehicle_saved']);

        return $wasSaved;
    }

    public function action(): void
    {
        \header('Content-Type: application/json');

        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        if (!$isPost) $this->admin->jsonError('Method not allowed');

        $input = $this->admin->auth->getJsonInput();
        $csrfValid = $this->admin->auth->validateCsrfJson($input);
        if (!$csrfValid) $this->admin->jsonError('Invalid request token. Please refresh and try again.');

        $action = $input['action'] ?? '';
        $id = (int) ($input['id'] ?? 0);

        try {
            $result = match ($action) {
                'save' => $this->save(id: $id, input: $input),
                'delete' => $this->deleteVehicle($id, (string) ($input['redirect_target'] ?? '')),
                'restore' => $this->restoreVehicle($id),
                'permanently_delete' => $this->permanentlyDeleteVehicle($id),
                'upload_image' => $this->uploadImage($id, $_FILES['image'] ?? []),
                'reorder' => $this->moveVehicle($id, (int) ($input['after'] ?? 0), (int) ($input['before'] ?? 0)),
                'reorder_images' => $this->reorderImages($id, (array) ($input['order'] ?? [])), // The add wizard's own photo grid
                'reorder_photo' => $this->movePhoto($id, (int) ($input['after'] ?? 0), (int) ($input['before'] ?? 0)),
                'rotate_photo' => $this->rotatePhoto($id, (int) ($input['degrees'] ?? 0)),
                'delete_photo' => $this->deletePhoto($id),
                default => throw new \InvalidArgumentException('Unknown action'),
            };

            $this->admin->jsonSuccess($result);
        } catch (\Exception $e) {
            $this->admin->jsonError($e->getMessage());
        }
    }

    // =========================================================================
    // Action helpers
    // =========================================================================

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function save(int $id, array $input): array
    {
        $fields = $this->fields($input);

        $slug = VehicleSettings::cleanSlug((string) ($input['slug'] ?? '') ?: ($fields['make'] . ' ' . $fields['model'] . ' ' . ($fields['year'] ?? '')));
        if ($slug === '') throw new \InvalidArgumentException('Address is required');

        $model = new Vehicle($this->database());
        $existing = $id === 0 ? null : $model->getById($id);
        if ($id !== 0 && !$existing) throw new \InvalidArgumentException('Vehicle not found');

        $name = VehiclePresenter::displayName($fields);
        $pageFields = [
            'url' => VehicleSettings::get()['listingSlug'] . '/' . $slug,
            'title' => $name,
            'description' => \trim((string) ($input['meta_description'] ?? '')),
            'robots' => $fields['is_published'] ? 'index,follow' : 'noindex,nofollow', // Hidden stays out of the sitemap
            'parent_page_id' => $this->listingPageId(),
        ];

        $pages = $this->pages();
        if ($id === 0) {
            $pageId = $pages->create($pageFields);
            try {
                $id = $model->create($pageId, $fields);
            } catch (\Throwable $e) {
                $pages->permanentDelete($pageId); // No vehicle to show for it: free the address instead of leaving an orphan page
                throw $e;
            }
            $this->logChange(action: 'Created', id: $id, name: $name);
        } else {
            $pages->update((int) $existing['page_id'], $pageFields); // Redirects the old url when the slug changed
            $model->update($id, $fields);
            $this->logChange(action: 'Updated', id: $id, name: $name);
        }

        $_SESSION['vehicle_saved'] = true;

        return ['success' => true, 'id' => $id];
    }

    /**
     * The form input as the columns it fills. Blank numbers become null, the description is cleaned of anything
     * outside the editor's allow-list, and the lists are stored as JSON.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function fields(array $input): array
    {
        $make = \trim((string) ($input['make'] ?? ''));
        $model = \trim((string) ($input['model'] ?? ''));
        if ($make === '' || $model === '') throw new \InvalidArgumentException('Make and model are required');

        $status = (string) ($input['status'] ?? '');
        $status = \in_array($status, VehiclePresenter::STATUSES, true) ? $status : null;

        $features = \array_values(\array_filter(\array_map(static fn ($f) => \trim((string) $f), (array) ($input['features'] ?? []))));

        $specs = [];
        foreach ((array) ($input['specs'] ?? []) as $spec) {
            $label = \trim((string) ($spec['label'] ?? ''));
            $value = \trim((string) ($spec['value'] ?? ''));
            if ($label !== '' && $value !== '') $specs[] = ['label' => \mb_substr($label, 0, 60), 'value' => \mb_substr($value, 0, 120)];
        }

        return [
            'status' => $status,
            'make' => \mb_substr($make, 0, 100),
            'model' => \mb_substr($model, 0, 255),
            'year' => $this->wholeNumber($input['year'] ?? null),
            'registration' => $this->registration($input['registration'] ?? null),
            'mileage' => $this->wholeNumber($input['mileage'] ?? null),
            'price' => $this->money($input['price'] ?? null),
            'engine' => \mb_substr(\trim((string) ($input['engine'] ?? '')), 0, 100) ?: null,
            'transmission' => \mb_substr(\trim((string) ($input['transmission'] ?? '')), 0, 100) ?: null,
            'fuel' => \mb_substr(\trim((string) ($input['fuel'] ?? '')), 0, 50) ?: null,
            'description' => VehicleHtml::sanitize((string) ($input['description'] ?? '')) ?: null, // The editor's DOMPurify is only a courtesy
            'features' => $features ? \json_encode($features, JSON_UNESCAPED_UNICODE) : null,
            'specs' => $specs ? \json_encode($specs, JSON_UNESCAPED_UNICODE) : null,
            'is_published' => !empty($input['is_published']),
        ];
    }

    private function wholeNumber(mixed $value): ?int
    {
        $text = \trim((string) $value);
        if ($text === '') return null;
        if (!\ctype_digit($text)) throw new \InvalidArgumentException('Year and mileage must be whole numbers');

        return (int) $text;
    }

    /** Upper case with single spaces, so "ab12  cde" is stored as "AB12 CDE" */
    private function registration(mixed $value): ?string
    {
        $text = \mb_strtoupper(\trim((string) \preg_replace('/\s+/', ' ', (string) $value)));

        return $text === '' ? null : \mb_substr($text, 0, 20);
    }

    private function money(mixed $value): ?string
    {
        $text = \trim((string) $value);
        if ($text === '') return null;
        if (!\is_numeric($text) || (float) $text < 0) throw new \InvalidArgumentException('Price must be a number');

        return \number_format((float) $text, 2, '.', '');
    }

    /**
     * Soft delete: the page goes to the Pages bin and the vehicle row stays, so a restore brings it all back.
     * An optional redirect sends the old address to another page of the site until the vehicle is restored
     *
     * @return array<string, mixed>
     */
    private function deleteVehicle(int $id, string $redirectTarget): array
    {
        $this->bin()->delete($id, $redirectTarget);

        return ['success' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function restoreVehicle(int $id): array
    {
        $this->bin()->restore($id);

        return ['success' => true];
    }

    /**
     * Admins only, and only from the bin. The page goes for good too: a restored page would be an empty 404,
     * and a soft-deleted row would keep the address from being reused
     *
     * @return array<string, mixed>
     */
    private function permanentlyDeleteVehicle(int $id): array
    {
        if (!$this->isAdmin()) throw new \RuntimeException('Permission denied');

        $model = new Vehicle($this->database());
        $vehicle = $model->getDeletedById($id);
        if (!$vehicle) throw new \InvalidArgumentException('Deleted vehicle not found');

        $images = new VehicleImage($this->database());
        $files = new VehicleFiles();
        foreach ($images->listFor($id) as $image) {
            $files->remove((string) $image['path'], $_SERVER['DOCUMENT_ROOT']);
        }
        $files->removeFolder($id, $_SERVER['DOCUMENT_ROOT']);

        $model->delete($id); // The gallery rows go with it
        $this->pages()->permanentDelete((int) $vehicle['page_id']);
        $this->logChange(action: 'Permanently deleted', id: $id, name: VehiclePresenter::displayName($vehicle));

        return ['success' => true];
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    private function uploadImage(int $vehicleId, array $file): array
    {
        if (!(new Vehicle($this->database()))->getById($vehicleId)) throw new \InvalidArgumentException('Save the vehicle before adding photos');

        $maxUpload = \Osmium\Modules\Admin\Services\OsmiumAdmin::getMaxUploadSize();
        $path = (new VehicleFiles())->store(vehicleId: $vehicleId, file: $file, maxBytes: $maxUpload['bytes'], documentRoot: $_SERVER['DOCUMENT_ROOT']);
        $imageId = (new VehicleImage($this->database()))->add($vehicleId, $path);

        return ['success' => true, 'image' => ['id' => $imageId, 'path' => $path]];
    }

    /**
     * $id is the photo's id; its vehicle comes from the photo
     *
     * @return array<string, mixed>
     */
    private function deletePhoto(int $id): array
    {
        $images = new VehicleImage($this->database());
        $image = $images->getById($id);
        if (!$image) throw new \InvalidArgumentException('Photo not found');

        (new VehicleFiles())->remove((string) $image['path'], $_SERVER['DOCUMENT_ROOT']);
        $images->delete($id);

        return ['success' => true];
    }

    /**
     * $id is the photo's id; the turned photo gets a new file name and path
     *
     * @return array<string, mixed>
     */
    private function rotatePhoto(int $id, int $degrees): array
    {
        $images = new VehicleImage($this->database());
        $image = $images->getById($id);
        if (!$image) throw new \InvalidArgumentException('Photo not found');

        $images->setPath($id, (new VehicleFiles())->rotate((string) $image['path'], $degrees, $_SERVER['DOCUMENT_ROOT']));

        return ['success' => true, 'id' => $id];
    }

    /**
     * @param array<mixed> $order
     * @return array<string, mixed>
     */
    private function reorderImages(int $vehicleId, array $order): array
    {
        (new VehicleImage($this->database()))->reorder($vehicleId, \array_map('intval', $order));

        return ['success' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function movePhoto(int $id, int $afterId, int $beforeId): array
    {
        $images = new VehicleImage($this->database());
        $image = $images->getById($id);
        if (!$image) throw new \InvalidArgumentException('Photo not found');

        $vehicleId = (int) $image['vehicle_id'];
        $ids = \array_map('intval', \array_column($images->listFor($vehicleId), 'id'));
        $images->reorder($vehicleId, VehicleOrder::place($ids, $id, $afterId, $beforeId));

        return ['success' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function moveVehicle(int $id, int $afterId, int $beforeId): array
    {
        $model = new Vehicle($this->database());
        $ids = \array_map('intval', \array_column($model->listAll(), 'id'));
        $model->reorder(VehicleOrder::place($ids, $id, $afterId, $beforeId));

        return ['success' => true];
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * @return array<int, array{title: string, url: string}>
     */
    private function linkTargets(): array
    {
        $trailingSlash = $this->config()->site->urlTrailingSlash ?? false;
        $targets = [];
        foreach ((new Vehicle($this->database()))->linkTargets() as $page) {
            $isHome = \in_array($page['url'], ['', '/'], true);
            $targets[] = [
                'title' => (string) ($page['title'] ?: $page['url']),
                'url' => $isHome ? '/' : '/' . $page['url'] . ($trailingSlash ? '/' : ''),
            ];
        }

        return $targets;
    }

    /** The listing page, created the first time a vehicle is saved so vehicles have breadcrumbs to lead back to */
    private function listingPageId(): int
    {
        $settings = VehicleSettings::get();
        $vehicles = new Vehicle($this->database());
        $existing = $vehicles->indexPageId($settings['listingSlug']);
        if ($existing !== null) return $existing;

        $binned = $vehicles->deletedIndexPageId($settings['listingSlug']); // Its address is still taken: bring it back rather than fail on the clash
        if ($binned !== null) {
            $this->pages()->restore($binned);

            return $binned;
        }

        return $this->pages()->create([
            'url' => $settings['listingSlug'],
            'title' => $settings['listingTitle'],
            'description' => '',
            'robots' => 'index,follow',
        ]);
    }

    private function pages(): AdminPages
    {
        return new AdminPages(
            page: $this->admin->model->page,
            urlTrailingSlash: $this->config()->site->urlTrailingSlash ?? false,
        );
    }

    private function bin(): VehicleBin
    {
        return new VehicleBin(new Vehicle($this->database()), $this->pages(), $this->logChange(...));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatVehicle(array $row): array
    {
        $trailingSlash = $this->config()->site->urlTrailingSlash ?? false;
        $status = (string) ($row['status'] ?? '');
        $isPublished = (bool) $row['is_published'];

        return $row + [
            'name' => VehiclePresenter::displayName($row),
            'url_path' => '/' . $row['url'] . ($trailingSlash ? '/' : ''),
            'edit_url' => $this->getBasePath() . 'vehicles/edit/?id=' . (int) $row['id'],
            'status_label' => $isPublished ? ($status ?: 'Unset') : 'Hidden',
            'status_class' => $isPublished ? match ($status) {
                'For Sale' => 'success',
                'Reserved' => 'warning',
                'Sold' => 'danger',
                default => 'secondary',
            } : 'secondary',
            'price_label' => isset($row['price']) ? VehiclePresenter::money($row['price']) : '-',
            'price_sort' => (float) ($row['price'] ?? 0),
            'date_sort' => (string) ($row['created_at'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatRecent(array $row): array
    {
        $changed = \max($row['updated_at'] ?? '', $row['deleted_at'] ?? '', $row['created_at']);

        return $this->formatVehicle($row) + ['updated_label' => \date('j M Y, g:ia', (\strtotime((string) $changed) ?: 0))];
    }

    private function logChange(string $action, int $id, string $name): void
    {
        $this->admin->model->changelog->log(
            description: $action . ': ' . $name,
            recordType: self::RECORD_TYPE,
            recordId: $id,
        );
    }

    private function database(): OsmiumPDO
    {
        $database = $this->osmium->dataSource;
        $isMissing = $database === null;
        if ($isMissing) throw new \LogicException('The database is not connected');

        return $database;
    }

    private function config(): Config
    {
        $config = $this->osmium->config;
        $isMissing = $config === null;
        if ($isMissing) throw new \LogicException('The site config is not loaded');

        return $config;
    }
}
