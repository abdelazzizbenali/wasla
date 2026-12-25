USE transit_db;
CREATE TABLE IF NOT EXISTS web_reservations (
 order_id BIGINT UNSIGNED PRIMARY KEY,
 product_id INT UNSIGNED NOT NULL,
 FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
 FOREIGN KEY (product_id) REFERENCES fare_products(product_id)
);
