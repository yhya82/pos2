<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * trg_sales_returns_sync_status_ins/upd used to flip a sale straight to
 * 'refunded' the moment ANY return was recorded against it — one item out
 * of five returned looked identical, to every revenue/transaction-count
 * query, to the whole sale being reversed. Every one of those queries
 * filters on status = 'completed', so the sale's FULL total_amount and its
 * transaction disappeared from the Dashboard and from every Reports view
 * that isn't line-item-level, instead of just the refunded item's share.
 *
 * This adds a 'partially_refunded' status (only reached when at least one
 * line still has unreturned quantity; 'refunded' now means every line has
 * been fully returned) and a v_sale_net_totals view — the sale-level
 * sibling of v_realized_profit_lines' existing net_revenue math — so a
 * partially-refunded sale keeps contributing its real net figure instead
 * of being treated as if it never happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE sales MODIFY COLUMN status ENUM('completed','voided','refunded','partially_refunded') NOT NULL DEFAULT 'completed'");

        DB::unprepared('DROP TRIGGER IF EXISTS trg_sales_returns_sync_status_ins');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_sales_returns_sync_status_upd');

        // Fires on the LINE ITEM, not the sales_returns header: processReturn()
        // inserts the header (status already 'completed') first and its line
        // items after, in the same transaction — a trigger on the header's own
        // INSERT would fire before any of this return's own line items exist
        // yet, so it could never see what THIS return actually covers. Line
        // items are also immutable once inserted, so no UPDATE counterpart is
        // needed here.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_sales_return_line_items_sync_status
            AFTER INSERT ON sales_return_line_items
            FOR EACH ROW
            BEGIN
              DECLARE v_return_status VARCHAR(20);
              DECLARE v_sale_id BIGINT UNSIGNED;
              DECLARE v_unreturned_lines INT;

              SELECT sr.status INTO v_return_status FROM sales_returns sr WHERE sr.id = NEW.return_id;

              IF v_return_status = 'completed' THEN
                SELECT sli.sale_id INTO v_sale_id FROM sale_line_items sli WHERE sli.id = NEW.sale_line_item_id;

                SELECT COUNT(*) INTO v_unreturned_lines
                FROM sale_line_items sli
                WHERE sli.sale_id = v_sale_id
                  AND sli.quantity > COALESCE((
                    SELECT SUM(srli.quantity)
                    FROM sales_return_line_items srli
                    JOIN sales_returns sr ON sr.id = srli.return_id
                    WHERE srli.sale_line_item_id = sli.id AND sr.status = 'completed'
                  ), 0);

                UPDATE sales
                SET status = IF(v_unreturned_lines = 0, 'refunded', 'partially_refunded')
                WHERE id = v_sale_id AND status IN ('completed', 'partially_refunded');
              END IF;
            END
        SQL);

        // A return that starts 'pending' and is only later marked 'completed'
        // — its line items already exist by then, so this path never hits
        // the ordering problem the trigger above exists to avoid.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_sales_returns_sync_status_upd
            AFTER UPDATE ON sales_returns
            FOR EACH ROW
            BEGIN
              DECLARE v_unreturned_lines INT;
              IF NEW.status = 'completed' AND OLD.status <> 'completed' THEN
                SELECT COUNT(*) INTO v_unreturned_lines
                FROM sale_line_items sli
                WHERE sli.sale_id = NEW.original_sale_id
                  AND sli.quantity > COALESCE((
                    SELECT SUM(srli.quantity)
                    FROM sales_return_line_items srli
                    JOIN sales_returns sr ON sr.id = srli.return_id
                    WHERE srli.sale_line_item_id = sli.id AND sr.status = 'completed'
                  ), 0);
                UPDATE sales
                SET status = IF(v_unreturned_lines = 0, 'refunded', 'partially_refunded')
                WHERE id = NEW.original_sale_id AND status IN ('completed', 'partially_refunded');
              END IF;
            END
        SQL);

        $this->replaceViews();
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_sales_return_line_items_sync_status');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_sales_returns_sync_status_upd');

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_sales_returns_sync_status_ins
            AFTER INSERT ON sales_returns
            FOR EACH ROW
            BEGIN
              IF NEW.status = 'completed' THEN
                UPDATE sales SET status = 'refunded' WHERE id = NEW.original_sale_id AND status = 'completed';
              END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_sales_returns_sync_status_upd
            AFTER UPDATE ON sales_returns
            FOR EACH ROW
            BEGIN
              IF NEW.status = 'completed' AND OLD.status <> 'completed' THEN
                UPDATE sales SET status = 'refunded' WHERE id = NEW.original_sale_id AND status = 'completed';
              END IF;
            END
        SQL);

        DB::statement("UPDATE sales SET status = 'refunded' WHERE status = 'partially_refunded'");

        DB::statement("
            CREATE OR REPLACE VIEW v_daily_sales_summary AS
            SELECT
              DATE(sale_date)        AS sale_day,
              COUNT(*)                AS transaction_count,
              SUM(subtotal)            AS gross_subtotal,
              SUM(discount_amount)     AS total_discounts,
              SUM(total_amount)        AS total_revenue
            FROM sales
            WHERE status = 'completed'
            GROUP BY DATE(sale_date)
        ");

        DB::statement("
            CREATE OR REPLACE VIEW v_sales_by_cashier AS
            SELECT
              s.cashier_id,
              u.name              AS cashier_name,
              DATE(s.sale_date)    AS sale_day,
              COUNT(*)              AS transaction_count,
              SUM(s.total_amount)   AS total_revenue
            FROM sales s
            JOIN users u ON u.id = s.cashier_id
            WHERE s.status = 'completed'
            GROUP BY s.cashier_id, u.name, DATE(s.sale_date)
        ");

        DB::statement("
            CREATE OR REPLACE VIEW v_sales_by_payment_method AS
            SELECT
              pm.id               AS payment_method_id,
              pm.name             AS payment_method_name,
              DATE(s.sale_date)   AS sale_day,
              COUNT(*)             AS transaction_count,
              SUM(p.amount)        AS total_amount
            FROM payments p
            JOIN payment_methods pm ON pm.id = p.payment_method_id
            JOIN sales s ON s.id = p.sale_id
            WHERE s.status = 'completed'
            GROUP BY pm.id, pm.name, DATE(s.sale_date)
        ");

        DB::statement("
            CREATE OR REPLACE VIEW v_product_sales_summary AS
            SELECT
              sli.product_id,
              p.name                        AS product_name,
              SUM(sli.quantity)              AS total_qty_sold,
              SUM(sli.subtotal)              AS total_revenue,
              COUNT(DISTINCT sli.sale_id)    AS transaction_count,
              MAX(s.sale_date)               AS last_sold_at
            FROM sale_line_items sli
            JOIN sales s ON s.id = sli.sale_id
            JOIN products p ON p.id = sli.product_id
            WHERE s.status = 'completed'
            GROUP BY sli.product_id, p.name
        ");

        DB::statement('DROP VIEW IF EXISTS v_sale_net_totals');

        DB::statement("ALTER TABLE sales MODIFY COLUMN status ENUM('completed','voided','refunded') NOT NULL DEFAULT 'completed'");
    }

    private function replaceViews(): void
    {
        // Sale-level sibling of v_realized_profit_lines: total_amount (tax
        // included, same meaning as everywhere else "revenue" is shown) net
        // of whatever's been returned so far, including that refund's own
        // proportional share of the sale's tax — not just its subtotal.
        // Only 'completed'/'partially_refunded' sales appear here at all;
        // a FULLY refunded sale nets to ~zero anyway, and keeping it
        // excluded here matches the behavior every caller already had for
        // a full refund (only the partial case was ever broken).
        DB::statement("
            CREATE OR REPLACE VIEW v_sale_net_totals AS
            SELECT
              s.id            AS sale_id,
              s.sale_date,
              s.receipt_number,
              s.cashier_id,
              s.customer_id,
              s.status,
              (s.total_amount - COALESCE(ret.refunded_subtotal, 0)
                - CASE WHEN s.subtotal > 0
                       THEN ROUND(COALESCE(ret.refunded_subtotal, 0) / s.subtotal * s.tax_amount, 2)
                       ELSE 0 END)                                           AS net_revenue
            FROM sales s
            LEFT JOIN (
              SELECT li.sale_id, SUM(ROUND(srli.quantity * li.unit_price, 2)) AS refunded_subtotal
              FROM sales_return_line_items srli
              JOIN sales_returns sr   ON sr.id = srli.return_id AND sr.status = 'completed'
              JOIN sale_line_items li ON li.id = srli.sale_line_item_id
              GROUP BY li.sale_id
            ) ret ON ret.sale_id = s.id
            WHERE s.status IN ('completed', 'partially_refunded')
        ");

        DB::statement('
            CREATE OR REPLACE VIEW v_daily_sales_summary AS
            SELECT
              DATE(s.sale_date)       AS sale_day,
              COUNT(*)                 AS transaction_count,
              SUM(s.subtotal)           AS gross_subtotal,
              SUM(s.discount_amount)    AS total_discounts,
              SUM(snt.net_revenue)      AS total_revenue
            FROM sales s
            JOIN v_sale_net_totals snt ON snt.sale_id = s.id
            GROUP BY DATE(s.sale_date)
        ');

        DB::statement('
            CREATE OR REPLACE VIEW v_sales_by_cashier AS
            SELECT
              s.cashier_id,
              u.name               AS cashier_name,
              DATE(s.sale_date)     AS sale_day,
              COUNT(*)               AS transaction_count,
              SUM(snt.net_revenue)    AS total_revenue
            FROM sales s
            JOIN users u ON u.id = s.cashier_id
            JOIN v_sale_net_totals snt ON snt.sale_id = s.id
            GROUP BY s.cashier_id, u.name, DATE(s.sale_date)
        ');

        // Exactly one payment per sale (no split tender), so that one
        // payment method can stand in for the sale's own net revenue
        // directly — the raw payments.amount never changes after a refund.
        DB::statement('
            CREATE OR REPLACE VIEW v_sales_by_payment_method AS
            SELECT
              pm.id                AS payment_method_id,
              pm.name              AS payment_method_name,
              DATE(s.sale_date)    AS sale_day,
              COUNT(*)              AS transaction_count,
              SUM(snt.net_revenue)   AS total_amount
            FROM payments p
            JOIN payment_methods pm ON pm.id = p.payment_method_id
            JOIN sales s ON s.id = p.sale_id
            JOIN v_sale_net_totals snt ON snt.sale_id = s.id
            GROUP BY pm.id, pm.name, DATE(s.sale_date)
        ');

        DB::statement("
            CREATE OR REPLACE VIEW v_product_sales_summary AS
            SELECT
              sli.product_id,
              p.name                                                  AS product_name,
              SUM(sli.quantity - COALESCE(ret.returned_qty, 0))         AS total_qty_sold,
              SUM(sli.subtotal - COALESCE(ret.returned_amount, 0))      AS total_revenue,
              COUNT(DISTINCT sli.sale_id)                               AS transaction_count,
              MAX(s.sale_date)                                         AS last_sold_at
            FROM sale_line_items sli
            JOIN sales s ON s.id = sli.sale_id AND s.status IN ('completed', 'partially_refunded')
            JOIN products p ON p.id = sli.product_id
            LEFT JOIN (
              SELECT
                srli.sale_line_item_id,
                SUM(srli.quantity)                                  AS returned_qty,
                SUM(ROUND(srli.quantity * li.unit_price, 2))        AS returned_amount
              FROM sales_return_line_items srli
              JOIN sales_returns sr   ON sr.id = srli.return_id AND sr.status = 'completed'
              JOIN sale_line_items li ON li.id = srli.sale_line_item_id
              GROUP BY srli.sale_line_item_id
            ) ret ON ret.sale_line_item_id = sli.id
            GROUP BY sli.product_id, p.name
        ");
    }
};
