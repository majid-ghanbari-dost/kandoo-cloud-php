-- 0014_customer_invoice_views.sql — the §5 "new" mark on the customer's invoice list
-- (PHP-B, T-004: PRODUCT-LOGIC §5, last bullet — badges paid / balance due / new and the
-- "new invoice from <store>" banner). One row per (customer number, invoice) the customer has
-- opened: the Cloud records WHEN, and nothing else — the invoice it points at is already the
-- only thing the customer may see. The number is the identity the invoice already carries
-- (public_invoices.customer_phone); rows disappear with the invoice through the foreign key.
-- Never a number, code or token in the clear: no extra identity is stored.
-- Not contract-visible.

CREATE TABLE cloud_customer_invoice_views (
    phone           VARCHAR(32) NOT NULL,
    store_id        CHAR(36)    NOT NULL,
    invoice_id      CHAR(36)    NOT NULL,
    first_viewed_at BIGINT      NOT NULL,
    PRIMARY KEY (phone, store_id, invoice_id),
    KEY ix_customer_invoice_views_invoice (store_id, invoice_id),
    CONSTRAINT fk_customer_invoice_views_invoice
        FOREIGN KEY (store_id, invoice_id) REFERENCES public_invoices (store_id, invoice_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
