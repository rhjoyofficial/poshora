<?php

namespace App\Modules\Profit;

use App\Modules\Ads\Models\AdDay;
use App\Modules\Buying\Models\Purchase;
use App\Modules\Buying\SentBack;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Profit\Models\CostEntry;
use App\Support\Day;
use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/** The month as an Excel file: the same numbers as the pages, and the orders they come from. */
final class MonthFile
{
    private Writer $file;

    private Style $bold;

    private Style $taka;

    public function __construct(private readonly Facts $facts, private readonly Khata $khata, private readonly ByProduct $products) {}

    /**
     * Suppliers and bills are only for people who may open the purchases themselves.
     *
     * @return string where the file lies until it has been sent
     */
    public function write(Period $in, string $shop, bool $withPurchases): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'month');
        $options = new Options;
        $options->setColumnWidth(30, 1);
        $options->setColumnWidthForRange(17, 2, 12);
        $this->file = new Writer($options);
        $this->bold = (new Style)->withFontBold(true);
        $this->taka = (new Style)->withFormat('#,##0.00');
        $this->file->openToFile($path);

        $this->month($in, $shop);
        $this->products($in);
        $this->orders($in);
        $this->costs($in);
        if ($withPurchases) {
            $this->purchases($in);
        }
        $this->file->close();

        return $path;
    }

    private function month(Period $in, string $shop): void
    {
        $this->file->getCurrentSheet()->setName(__('profit.sheet.month'));
        $khata = $this->khata->of($in);
        $this->line($shop, substr($in->first, 0, 7));
        $this->line();
        $this->head('line', 'amount');
        $this->line(__('profit.lines.sales'), $khata['sales'] / 100.0);
        $this->line(__('ui.profit.kept'), $khata['kept'] / 100.0);
        foreach (['goods', 'courier', 'pay', 'refused', 'back', 'damaged'] as $name) {
            $this->line(__("profit.lines.$name"), -$khata[$name] / 100.0);
        }
        foreach ($khata['costs'] as $kind => $amount) {
            $this->line(__("ui.profit.kind.$kind"), -$amount / 100.0);
        }
        $this->line(__('profit.lines.left'), $khata['left'] / 100.0);
        $this->line();
        $this->line(__('profit.lines.on_the_way'), $khata['on_the_way']['total'] / 100.0);
        $this->line(__('profit.lines.no_cost'), $khata['missing']['cost']);
        $this->line(__('profit.lines.no_charge'), $khata['missing']['charge']);
        $this->line(__('profit.lines.no_worth'), $khata['missing']['damaged']);
        $this->line(__('profit.lines.unchecked'), $khata['unchecked']['orders']);
    }

    private function products(Period $in): void
    {
        $this->sheet('products');
        $this->head('product', 'pieces', 'back', 'sales', 'goods', 'courier', 'ads', 'left');
        $found = $this->products->of($in);
        $names = Product::withBinned()->whereKey(array_keys($found['products']))->pluck('name', 'id');
        foreach ($found['products'] as $id => $row) {
            $this->line((string) $names[$id], $row['pieces'], $row['back'], $row['sales'] / 100.0, $row['goods'] / 100.0, $row['courier'] / 100.0, $row['ads'] / 100.0, $row['left'] / 100.0);
        }
        if ($found['ads_left'] !== 0) {
            $this->line(__('profit.lines.ads_left'), null, null, null, null, null, $found['ads_left'] / 100.0, -$found['ads_left'] / 100.0);
        }
    }

    private function orders(Period $in): void
    {
        $this->sheet('orders');
        $this->head('order', 'delivered', 'came_back', 'total', 'goods', 'courier', 'left', 'why');
        foreach ($this->facts->orders($in, 'select number, total, paid, sold, back, refused, delivered_at, ended_at, cost, charge, pay, counts from known order by number') as $row) {
            $sale = ($row->sold ? $row->total : 0) - ($row->back ? $row->total : 0) + ($row->refused ? $row->paid : 0);
            $goods = ($row->sold ? (int) $row->cost : 0) - ($row->back ? (int) $row->cost : 0);
            $charge = $row->sold || $row->refused ? (int) $row->charge + (int) $row->pay : 0;
            $this->line(
                (int) $row->number, $row->sold ? $this->day($row->delivered_at) : null, $row->back || $row->refused ? $this->day($row->ended_at) : null,
                $sale / 100.0, $row->cost === null ? null : $goods / 100.0, $row->charge === null ? null : $charge / 100.0,
                $row->counts ? ($sale - $goods - $charge) / 100.0 : null,
                $row->counts ? null : (string) trans(! $row->refused && $row->cost === null ? 'profit.lines.no_cost' : 'profit.lines.no_charge'),
            );
        }
    }

    private function costs(Period $in): void
    {
        $this->sheet('costs');
        $this->head('day', 'kind', 'amount', 'product', 'note', 'by');
        foreach (CostEntry::query()->with('product')->whereBetween('day', [$in->first, $in->last])->orderBy('day')->orderBy('id')->lazy(500) as $row) {
            $this->line($row->day, __("ui.profit.kind.$row->kind"), $row->amount / 100.0, $row->product?->name, $row->note, $row->by_name);
        }
        foreach (AdDay::query()->join('campaigns', 'campaigns.id', '=', 'ad_days.campaign_id')->whereBetween('day', [$in->first, $in->last])->orderBy('day')->orderBy('ad_days.id')->toBase()->select('day', 'amount', 'name', 'by_name')->get() as $row) {
            $this->line($row->day, __('ui.profit.kind.ads'), $row->amount / 100.0, null, $row->name, $row->by_name);
        }
    }

    private function purchases(Period $in): void
    {
        $this->sheet('purchases');
        $this->head('day', 'supplier', 'bill', 'goods_name', 'pieces', 'for_goods', 'transport', 'gone', 'gone_amount', 'by');
        foreach (Purchase::query()->with(['supplier', 'lines'])->whereNull('undone_at')->whereBetween('day', [$in->first, $in->last])->orderBy('day')->orderBy('id')->lazy(200)->chunk(200) as $some) {
            $gone = SentBack::all($some);
            foreach ($some as $row) {
                foreach ($row->lines as $line) {
                    $back = $gone[$row->id][$line->variant_id] ?? ['pieces' => 0, 'amount' => 0];
                    $this->line(
                        $row->day, $row->supplier->name ?? __('ui.buying.market'), $row->bill, trim("$line->name $line->label"),
                        $line->quantity, $line->amount / 100.0, $line->share / 100.0, $back['pieces'], $back['amount'] / 100.0, $row->by_name,
                    );
                }
            }
        }
    }

    private function sheet(string $name): void
    {
        $this->file->addNewSheetAndMakeItCurrent()->setName(__("profit.sheet.$name"));
    }

    private function head(string ...$names): void
    {
        $this->file->addRow(new Row(array_values(array_map(fn (string $name) => new StringCell(__("profit.head.$name"), $this->bold), $names))));
    }

    /** Text stays text, also when a buyer's or a seller's words begin like a formula. */
    private function line(string|int|float|null ...$values): void
    {
        $this->file->addRow(new Row(array_values(array_map(fn (string|int|float|null $value): Cell => match (true) {
            is_int($value) => new NumericCell($value),
            is_float($value) => new NumericCell($value, $this->taka),
            default => new StringCell((string) $value),
        }, $values))));
    }

    private function day(string $moment): string
    {
        return Day::first(Carbon::parse($moment));
    }
}
