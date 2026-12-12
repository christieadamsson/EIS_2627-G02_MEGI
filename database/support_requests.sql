-- =========================================================
-- Customer service requests (7_customerservice.html -> staff page 5_staff.html)
-- Run AFTER schema.sql (schema.sql recreates the cms database).
--
-- Anyone can send a request (no login needed). It gets a timestamp and shows up for staff,
-- who mark it as handled. The tracking number is kept as the customer typed it (no foreign key:
-- a message may mention any number); the staff list shows the order's status when that order exists.
-- =========================================================
USE cms;

CREATE TABLE support_request (
    request_id      INT AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100) NOT NULL,
    email           VARCHAR(150) NOT NULL,
    tracking_number VARCHAR(10)  NULL,                  -- what the customer typed, e.g. RR-1006 (= order 6)
    message         VARCHAR(2000) NOT NULL,
    status          ENUM('Open','Handled') NOT NULL DEFAULT 'Open',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_by      INT      NULL,
    handled_at      DATETIME NULL,
    FOREIGN KEY (handled_by) REFERENCES staff(user_id)   ON DELETE SET NULL,
    INDEX idx_support_status (status, created_at)
);

-- Two sample requests: one still open, one already handled by Sofia Staff (user 3)
INSERT INTO support_request (name, email, tracking_number, message, status, created_at, handled_by, handled_at) VALUES
('Carla Cliente', 'client@pdp.pt', 'RR-1001',
 'Hello, my parcel shows as delivered but I would like to see the proof of delivery. Thank you!',
 'Handled', NOW() - INTERVAL 2 DAY, 3, NOW() - INTERVAL 1 DAY),
('Rui Moreira', 'rui.moreira@example.com', NULL,
 'Do you also deliver to Vila Nova de Gaia on Saturdays? I want to send a small box to my mother.',
 'Open', NOW() - INTERVAL 3 HOUR, NULL, NULL);
