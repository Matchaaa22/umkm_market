CREATE DATABASE IF NOT EXISTS umkm_market CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE umkm_market;

CREATE TABLE users (
 id INT AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 email VARCHAR(150) NOT NULL UNIQUE,
 password VARCHAR(255) NOT NULL,
 role ENUM('admin','seller','customer') NOT NULL DEFAULT 'customer',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE stores (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL UNIQUE,
 store_name VARCHAR(150) NOT NULL,
 description TEXT,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_store_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE products (
 id INT AUTO_INCREMENT PRIMARY KEY,
 store_id INT NOT NULL,
 name VARCHAR(180) NOT NULL,
 description TEXT,
 category VARCHAR(100),
 price DECIMAL(12,2) NOT NULL,
 stock INT NOT NULL DEFAULT 0,
 image_url VARCHAR(500),
 status ENUM('active','inactive') NOT NULL DEFAULT 'active',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_products_search(name,category),
 CONSTRAINT fk_product_store FOREIGN KEY(store_id) REFERENCES stores(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE orders (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 total_amount DECIMAL(12,2) NOT NULL,
 shipping_address TEXT NOT NULL,
 phone VARCHAR(30) NOT NULL,
 status ENUM('pending','paid','processing','shipped','completed','cancelled') DEFAULT 'pending',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_order_user FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE order_items (
 id INT AUTO_INCREMENT PRIMARY KEY,
 order_id INT NOT NULL,
 product_id INT NOT NULL,
 quantity INT NOT NULL,
 price DECIMAL(12,2) NOT NULL,
 CONSTRAINT fk_item_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE,
 CONSTRAINT fk_item_product FOREIGN KEY(product_id) REFERENCES products(id)
) ENGINE=InnoDB;

CREATE TABLE reviews (
 id INT AUTO_INCREMENT PRIMARY KEY,
 product_id INT NOT NULL,
 user_id INT NOT NULL,
 rating TINYINT NOT NULL,
 comment TEXT NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT chk_rating CHECK(rating BETWEEN 1 AND 5),
 CONSTRAINT fk_review_product FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE,
 CONSTRAINT fk_review_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE promotions (
 id INT AUTO_INCREMENT PRIMARY KEY,
 store_id INT NOT NULL,
 title VARCHAR(150) NOT NULL,
 description TEXT,
 discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
 start_date DATE,
 end_date DATE,
 status ENUM('active','inactive') DEFAULT 'active',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_promo_store FOREIGN KEY(store_id) REFERENCES stores(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Akun admin demo:
-- Email: admin@ummarket.test
-- Password: password
-- Ganti password setelah login pertama kali.
INSERT INTO users(name,email,password,role) VALUES
('Administrator','admin@ummarket.test','$2y$12$WzmT3whwd6.g3xz1vx4JO.z862Fja4r0cHcNzJ8CJ86k/NI/9/Pr2','admin');

-- Data contoh toko/produk (akun seller dibuat melalui halaman Daftar).
