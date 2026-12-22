<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\SmartLink;
use App\Models\Visit;
use App\Services\TableSessionService;
use Illuminate\Http\Request;

class SmartLinkController extends Controller
{
    public function __construct(private TableSessionService $sessions) {}

    public function open(Request $request, string $code)
    {
        $link = SmartLink::with(['business', 'restaurant.business', 'table'])
            ->where('code', $code)
            ->where('active', true)
            ->firstOrFail();

        $source = in_array($request->query('via'), ['nfc', 'qr'], true) ? $request->query('via') : 'direct';

        Visit::create([
            'smart_link_id' => $link->id,
            'source' => $source,
            'ip_hash' => hash('sha256', ($request->ip() ?? '').'|'.config('app.key')),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            'visited_at' => now(),
        ]);

        if ($link->type === 'review') {
            return redirect()->away($link->destination_url ?: $link->business->google_review_url ?: '/');
        }

        if ($link->restaurant_table_id && $link->table) {
            $session = $this->sessions->openOrJoin($link->table, $source);

            if ($request->hasSession()) {
                $request->session()->put('customer_table_'.$link->restaurant_id, [
                    'id' => $link->restaurant_table_id,
                    'session_id' => $session->id,
                    'session_token' => $session->token,
                    'origin' => $source,
                    'expires_at' => now()->addHours(2)->timestamp,
                ]);
            }
        }

        return redirect()->route('public.menu', $link->business->slug);
    }
}
