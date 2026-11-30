<?php

namespace App\Support;

use App\Models\Order;
use App\Models\EdmSubmissionAttempt;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/** Only redirect to the order tied to the existing action. Never accept an arbitrary URL. */
final class OrderInvoiceReturn
{
    public static function redirect(?int $singleOrder=null): ?RedirectResponse
    {
        $request=request();
        if ($request->input('return_view')!=='order') return null;
        $order=$request->route('order');
        $attempt=$request->route('attempt');
        $invoice=$request->route('invoice');
        $id=$singleOrder;
        if ($order instanceof Order) $id=$order->id;
        elseif ($attempt instanceof EdmSubmissionAttempt) {
            $id=DB::table('invoice_preparations')->where('id',$attempt->invoice_preparation_id)->value('order_id');
        } elseif (is_numeric($invoice) && (int)$invoice>0) {
            $id=DB::table('edm_live_invoices')->where('id',(int)$invoice)->value('order_id');
        }
        if (!$id || !Order::query()->whereKey($id)->exists()) return null;
        return redirect()->to(route('admin.orders.show',$id).'#order-invoice');
    }
}
