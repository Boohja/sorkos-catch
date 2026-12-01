<?php

declare(strict_types=1);

namespace Catch\Controllers\Web;

use Catch\Core\View;
use Catch\Http\Request;
use Catch\Http\Response;
use Catch\Repositories\ActionRepository;
use Catch\Repositories\DeviceRepository;
use Catch\Repositories\FilterRepository;
use Catch\Repositories\TagRepository;
use Catch\Services\AuthService;
use Catch\Services\Csrf;
use Catch\Services\FilterService;
use Catch\Support\CaptureFilter;
use InvalidArgumentException;

final class FilterController
{
    public function __construct(
        private readonly View $view,
        private readonly AuthService $auth,
        private readonly Csrf $csrf,
        private readonly FilterRepository $filters,
        private readonly TagRepository $tags,
        private readonly DeviceRepository $devices,
        private readonly ActionRepository $actions,
        private readonly FilterService $service,
    ) {
    }

    public function index(): void
    {
        $user = $this->user();
        $filters = $this->filters->all($user['id']);
        $this->view->render('filters/index', [
            'title' => 'Filters', 'user' => $user, 'filters' => $filters, 'csrf' => $this->csrf->token(),
        ]);
    }

    public function editor(\Base $f3, array $params): void
    {
        $user = $this->user();
        $id = $params['id'] ?? null;
        $filter = $id !== null ? $this->filters->find($id, $user['id']) : [
            'name' => '', 'enabled' => true, 'threshold' => 2, 'tags' => [], 'action_id' => null, 'stop_processing' => false,
            'conditions' => [['field' => 'content', 'operator' => 'contains', 'term' => '', 'weight' => 2]],
        ];
        if (!$filter) {
            $this->view->render('errors/404', ['title' => 'Not found', 'user' => $user], 404);
            return;
        }
        $devices = $this->devices->physicalDeviceOptions($user['id']);
        foreach ($this->deviceIds($filter['conditions']) as $deviceId) {
            $devices[$deviceId] ??= 'Unavailable device';
        }
        $fieldNames = array_keys(CaptureFilter::FIELDS);
        $this->view->render('filters/edit', [
            'title' => $id === null ? 'New filter' : 'Edit filter', 'user' => $user, 'filterId' => $id,
            'filter' => $filter, 'availableTags' => $this->tags->list($user['id']),
            'filterFields' => CaptureFilter::FIELDS, 'filterDevices' => $devices,
            'filterConditionConfig' => json_encode([
                'operators' => array_combine($fieldNames, array_map(CaptureFilter::operatorsForField(...), $fieldNames)),
                'noValue' => array_values(array_filter(
                    array_keys(CaptureFilter::OPERATORS), static fn (string $operator): bool => !CaptureFilter::requiresValue($operator),
                )),
                'device' => CaptureFilter::DEVICE_OPERATORS,
            ], JSON_THROW_ON_ERROR),
            'filterOperators' => CaptureFilter::OPERATORS, 'filterActions' => $this->actions->all($user['id']),
            'filterConditions' => json_encode($filter['conditions'], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ]);
    }

    public function save(\Base $f3, array $params): never
    {
        $user = $this->user();
        $input = Request::json();
        $this->guard($input, true);
        $id = $params['id'] ?? null;
        $existing = $id !== null ? $this->filters->find($id, $user['id']) : null;
        if ($id !== null && !$existing) {
            Response::json(['error' => 'Filter not found.'], 404);
        }
        try {
            $filter = CaptureFilter::draft($input, true);
            if ($filter['action_id'] !== null && !$this->actions->find($filter['action_id'], $user['id'])) {
                throw new InvalidArgumentException('Choose an action from your account.');
            }
            $deviceIds = $this->deviceIds($filter['conditions']);
            if ($deviceIds) {
                $known = array_keys($this->devices->physicalDeviceOptions($user['id']));
                if (array_diff($deviceIds, $known, $this->deviceIds($existing['conditions'] ?? []))) {
                    throw new InvalidArgumentException('Choose a device from your account.');
                }
            }
            $this->filters->save($id, $user['id'], $filter);
        } catch (InvalidArgumentException $error) {
            Response::json(['error' => $error->getMessage()], 422);
        }
        $_SESSION['flash_success'] = 'Filter saved.';
        Response::json(['redirect' => '/filters']);
    }

    public function preview(): never
    {
        $user = $this->user();
        $input = Request::json();
        $this->guard($input, true);
        session_write_close();
        try {
            $filter = CaptureFilter::draft($input);
            $id = is_string($input['filter_id'] ?? null) ? $input['filter_id'] : null;
            Response::json($this->service->preview($filter, $user, $id));
        } catch (InvalidArgumentException $error) {
            Response::json(['error' => $error->getMessage()], 422);
        }
    }

    public function toggle(\Base $f3, array $params): never
    {
        $user = $this->user();
        $this->guard($_POST);
        $this->filters->setEnabled($params['id'], $user['id'], ($_POST['enabled'] ?? '') === '1');
        Response::redirect('/filters');
    }

    public function delete(\Base $f3, array $params): never
    {
        $user = $this->user();
        $this->guard($_POST);
        $this->filters->delete($params['id'], $user['id']);
        Response::redirect('/filters');
    }

    private function deviceIds(array $conditions): array
    {
        $devices = [];
        foreach ($conditions as $condition) {
            if (in_array($condition['operator'], CaptureFilter::DEVICE_OPERATORS, true)) {
                $devices[] = $condition['term'];
            }
        }
        return $devices;
    }

    private function user(): array
    {
        return $this->auth->user() ?? Response::redirect('/login');
    }

    private function guard(array $input, bool $json = false): void
    {
        if ($this->csrf->valid(is_string($input['_csrf'] ?? null) ? $input['_csrf'] : null)) {
            return;
        }
        if ($json) {
            Response::json(['error' => 'Your session expired. Refresh and try again.'], 419);
        }
        $_SESSION['flash_error'] = 'Your session expired. Refresh and try again.';
        Response::redirect('/filters');
    }
}
