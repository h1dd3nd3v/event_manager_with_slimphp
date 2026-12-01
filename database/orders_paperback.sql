-- Active: 1769993546813@@mysql-streaming-serv-streaming-service-db.f.aivencloud.com@26040@mysanko1_api_database
ALTER TABLE orders
    MODIFY product_format ENUM('ebook', 'hardcover', 'paperback') NOT NULL;
