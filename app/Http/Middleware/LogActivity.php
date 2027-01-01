<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records every change made through the API (create / update / delete and actions such as void,
 * payments, imports), sign-ins (including failed ones), sign-outs and PDF / CSV downloads, with the
 * user, IP address and browser. Plain page views (other GET requests) are not recorded.
 *
 * A controller can add detail to its entry with
 * $request->attributes->set('activity', ['action' => ..., 'changes' => [...]]).
 */
class LogActivity
{
    private const RESOURCES = [
        'invoices' => 'invoice', 'products' => 'product', 'customers' => 'customer', 'suppliers' => 'supplier',
        'purchases' => 'purchase', 'stores' => 'store', 'stock-transfers' => 'stock transfer',
        'shipments' => 'shipment', 'whatsapp-orders' => 'WhatsApp order', 'categories' => 'category',
        'brands' => 'brand', 'vehicle-brands' => 'vehicle brand', 'vehicle-models' => 'vehicle model',
        'users' => 'user', 'roles' => 'role', 'settings' => 'settings', 'accounting' => 'the accounting system', 'stock-in' => 'Stock In', 'accounts-stock' => 'stock from Janatha Accounts', 'accounts-link' => 'stock sent by Janatha Accounts', 'user' => 'own account',
    ];

    /** Sub-actions on a record, e.g. POST /invoices/5/void. */
    private const ACTIONS = [
        'void' => 'Voided', 'number' => 'Changed number of', 'retry' => 'Retried', 'sync' => 'Sent all invoices to', 'payments' => 'Recorded payment on', 'entries' => 'Recorded stock in for', 'stock-in' => 'Switched Stock In on or off in', 'adjust-stock' => 'Adjusted stock of', 'receive' => 'Received', 'reject' => 'Rejected',
        'move' => 'Moved', 'status' => 'Changed status of', 'import' => 'Imported', 'flush' => 'Flushed',
        'maintenance' => 'Toggled maintenance mode in', 'password' => 'Changed password of',
        'pdf' => 'Downloaded PDF of', 'whatsapp' => 'Prepared WhatsApp message for', 'delivery-note' => 'Printed delivery note for', 'delivery-details' => 'Edited delivery note details for', 'flag' => 'Changed star or remark of', 'export' => 'Exported', 'template' => 'Downloaded import template of',
    ];

    private const HIDDEN_INPUT = ['password', 'password_confirmation', 'current_password', 'token'];

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            if (! $this->shouldLog($request, $response)) {
                return;
            }
            $this->record($request, $response);
        } catch (Throwable $e) {
            report($e); // logging must never break a request
        }
    }

    private function shouldLog(Request $request, Response $response): bool
    {
        $path = Str::after($request->path(), 'api/');
        if ($path === 'login') {
            return true; // success and failure
        }
        if ($response->getStatusCode() >= 400) {
            // Refused changes (no permission, invalid data, conflicts) are kept too; failed page loads are not.
            return ! $request->isMethod('GET') && ! in_array($response->getStatusCode(), [401, 404, 405, 429], true);
        }
        if ($request->isMethod('GET')) {
            return (bool) preg_match('~/(pdf|delivery-note|export|template)$~', $path) || ($request->input('format') === 'csv');
        }

        return true;
    }

    private function record(Request $request, Response $response): void
    {
        $path = Str::after($request->path(), 'api/');
        $status = $response->getStatusCode();
        $extra = $request->attributes->get('activity', []);
        [$action, $description, $model] = $path === 'login'
            ? $this->describeLogin($request, $status)
            : $this->describe($request, $response, $path);

        $user = $request->user() ?? ($path === 'login' && $status < 400 ? User::findForLogin((string) $request->input('login', $request->input('email'))) : null);

        AuditLog::create([
            'user_id' => $user?->id,
            'action' => $extra['action'] ?? $action,
            'description' => $description,
            'model_type' => $model ? $model::class : null,
            'model_id' => $model?->getKey(),
            'changes' => array_filter([
                'input' => $this->input($request) ?: null,
                'details' => $extra['changes'] ?? null,
                'error' => $status >= 400 ? $this->errorMessage($response) : null,
                ...app(\App\Support\ActivityRecorder::class)->pull(),
            ]) ?: null,
            'method' => $request->method(),
            'path' => '/'.$request->path(),
            'status' => $status,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
        ]);
    }

    private function describeLogin(Request $request, int $status): array
    {
        return $status < 400
            ? ['auth.login', 'Signed in', null]
            : ['auth.login_failed', 'Failed sign-in attempt for '.Str::limit((string) $request->input('login', $request->input('email')), 100), null];
    }

    private function describe(Request $request, Response $response, string $path): array
    {
        if ($path === 'logout') {
            return ['auth.logout', 'Signed out', null];
        }

        $segments = explode('/', $path);
        $resourceKey = $segments[0];
        $resource = self::RESOURCES[$resourceKey] ?? str_replace('-', ' ', $resourceKey);
        $sub = count($segments) > 1 ? end($segments) : null;
        $sub = $sub !== null && isset(self::ACTIONS[$sub]) ? $sub : null;

        $model = collect($request->route()?->parameters() ?? [])->first(fn ($p) => $p instanceof Model);
        $subject = $this->subject($model) ?? $this->subject($this->responseBody($response));

        $verb = $sub ? self::ACTIONS[$sub] : match ($request->method()) {
            'POST' => 'Created',
            'PUT', 'PATCH' => 'Updated',
            'DELETE' => 'Deleted',
            default => 'Opened',
        };
        $action = Str::slug($resource, '_').'.'.($sub ? Str::slug($sub, '_') : strtolower(match ($request->method()) {
            'POST' => 'create', 'PUT', 'PATCH' => 'update', 'DELETE' => 'delete', default => 'view',
        }));

        $description = trim("{$verb} {$resource}".($subject ? " {$subject}" : ''));
        $status = $response->getStatusCode();
        if ($status >= 400) {
            $why = match (true) {
                $status === 403 => 'no permission',
                $status === 422 => 'invalid data',
                $status === 409 => 'conflict',
                default => 'error '.$status,
            };
            $description = 'Refused: '.lcfirst($description).' ('.$why.')';
            $action .= '_refused';
        }

        return [$action, $description, $model];
    }

    /** A recognisable name for a record: its number, code or name. */
    private function subject(mixed $record): ?string
    {
        if ($record instanceof Model) {
            $record = $record->getAttributes();
        }
        if (! is_array($record)) {
            return null;
        }
        foreach (['invoice_no', 'order_no', 'shipment_no', 'transfer_no', 'reference_no', 'item_code', 'name', 'code'] as $key) {
            if (! empty($record[$key]) && is_scalar($record[$key])) {
                return (string) $record[$key];
            }
        }

        return isset($record['id']) ? '#'.$record['id'] : null;
    }

    /** The reason a refused request gave (validation messages or error text). */
    private function errorMessage(Response $response): ?string
    {
        $body = $this->responseBody($response);
        if (! $body) {
            return null;
        }
        $text = ! empty($body['errors']) ? collect($body['errors'])->flatten()->join(' ') : ($body['message'] ?? null);

        return $text ? Str::limit((string) $text, 500) : null;
    }

    private function responseBody(Response $response): ?array
    {
        $type = (string) $response->headers->get('Content-Type');
        if (! str_contains($type, 'json')) {
            return null;
        }
        $data = json_decode((string) $response->getContent(), true);

        return is_array($data) ? $data : null;
    }

    /** What was submitted, minus passwords and files, kept small. */
    private function input(Request $request): array
    {
        $input = collect($request->except(self::HIDDEN_INPUT))->map(function ($value) {
            if (is_object($value)) {
                return '[file]';
            }

            return $value;
        })->all();

        foreach ($request->allFiles() as $key => $file) {
            $input[$key] = '[file] '.(is_array($file) ? count($file).' files' : $file->getClientOriginalName());
        }

        $json = json_encode($input);

        return strlen((string) $json) > 4000 ? ['_truncated' => Str::limit((string) $json, 4000)] : $input;
    }
}
