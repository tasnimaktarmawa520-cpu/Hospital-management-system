-- HIRA Hospital Database Schema
-- Compatible with MySQL / MariaDB (XAMPP & InfinityFree)

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin', 'receptionist', 'doctor', 'lab_staff', 'billing_staff', 'patient') NOT NULL,
    phone VARCHAR(25) DEFAULT '',
    status ENUM('Active', 'Inactive') DEFAULT 'Active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Doctor profiles and available consultation slots
CREATE TABLE IF NOT EXISTS doctors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    name VARCHAR(120) NOT NULL,
    department VARCHAR(80) NOT NULL,
    qualification VARCHAR(150) NOT NULL,
    available_days VARCHAR(120) NOT NULL,
    time_slots VARCHAR(255) NOT NULL,
    consultation_fee DECIMAL(10, 2) NOT NULL DEFAULT 500.00,
    status ENUM('Available', 'Unavailable') DEFAULT 'Available',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Patient records (user_id is optional for walk-in patients)
CREATE TABLE IF NOT EXISTS patients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_code VARCHAR(30) NOT NULL UNIQUE,
    user_id INT NULL,
    full_name VARCHAR(120) NOT NULL,
    age INT NOT NULL,
    gender ENUM('Male', 'Female', 'Other') NOT NULL,
    phone VARCHAR(25) NOT NULL,
    blood_group VARCHAR(10) DEFAULT '',
    address VARCHAR(255) DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Appointment bookings & emergency priority flags
CREATE TABLE IF NOT EXISTS appointments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    doctor_id INT NOT NULL,
    appointment_date DATE NOT NULL,
    time_slot VARCHAR(30) NOT NULL,
    status ENUM('Requested', 'Scheduled', 'Completed', 'Cancelled') DEFAULT 'Scheduled',
    is_emergency TINYINT(1) DEFAULT 0,
    reason VARCHAR(255) DEFAULT '',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Doctor consultation & prescription notes
CREATE TABLE IF NOT EXISTS visit_notes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT NOT NULL,
    patient_id INT NOT NULL,
    doctor_id INT NOT NULL,
    symptoms TEXT NOT NULL,
    diagnosis TEXT NOT NULL,
    prescription TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Lab test reports
CREATE TABLE IF NOT EXISTS lab_results (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    test_name VARCHAR(150) NOT NULL,
    result_value TEXT NOT NULL,
    normal_range VARCHAR(100) DEFAULT '',
    remarks TEXT,
    test_date DATE NOT NULL,
    added_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Patient bills and payment tracking
CREATE TABLE IF NOT EXISTS bills (
    id INT AUTO_INCREMENT PRIMARY KEY,
    bill_no VARCHAR(30) NOT NULL UNIQUE,
    patient_id INT NOT NULL,
    appointment_id INT NULL,
    service_details TEXT NOT NULL,
    total_amount DECIMAL(10, 2) NOT NULL,
    paid_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    due_amount DECIMAL(10, 2) NOT NULL,
    payment_status ENUM('Unpaid', 'Partly Paid', 'Paid') DEFAULT 'Unpaid',
    correction_reason TEXT NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    bill_id INT NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    payment_method VARCHAR(50) NOT NULL DEFAULT 'Cash',
    received_by INT NULL,
    paid_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (bill_id) REFERENCES bills(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Sample seed data for testing (default password: 123456)
-- ------------------------------------------------------------

INSERT INTO users (full_name, email, password, role, phone) VALUES
('System Admin', 'admin@hira.com', '123456', 'admin', '01711000001'),
('Sadia Afrin', 'reception@hira.com', '123456', 'receptionist', '01711000002'),
('Dr. Kamrul Hasan', 'doctor1@hira.com', '123456', 'doctor', '01711000003'),
('Dr. Nusrat Jahan', 'doctor2@hira.com', '123456', 'doctor', '01711000004'),
('Mehedi Lab Tech', 'lab@hira.com', '123456', 'lab_staff', '01711000005'),
('Rashed Accounts', 'billing@hira.com', '123456', 'billing_staff', '01711000006'),
('Rahim Uddin', 'patient@hira.com', '123456', 'patient', '01811000007');

INSERT INTO doctors (user_id, name, department, qualification, available_days, time_slots, consultation_fee, status) VALUES
(3, 'Dr. Kamrul Hasan', 'Medicine', 'MBBS, FCPS (Medicine)', 'Sat, Sun, Mon, Tue, Wed', '09:00 AM,09:30 AM,10:00 AM,10:30 AM,11:00 AM,04:00 PM,04:30 PM', 800.00, 'Available'),
(4, 'Dr. Nusrat Jahan', 'Cardiology', 'MBBS, MD (Cardiology)', 'Sun, Tue, Thu', '10:00 AM,10:30 AM,11:00 AM,11:30 AM,05:00 PM,05:30 PM', 1000.00, 'Available');

INSERT INTO patients (patient_code, user_id, full_name, age, gender, phone, blood_group, address) VALUES
('PT-2026-0001', 7, 'Rahim Uddin', 34, 'Male', '01811000007', 'B+', 'Uttara Sector 7, Dhaka'),
('PT-2026-0002', NULL, 'Farhana Akter', 27, 'Female', '01911000008', 'O+', 'Mirpur 10, Dhaka');

INSERT INTO appointments (patient_id, doctor_id, appointment_date, time_slot, status, is_emergency, reason, created_by) VALUES
(1, 1, CURDATE(), '10:00 AM', 'Scheduled', 0, 'Fever and body ache', 2),
(2, 2, CURDATE(), '10:30 AM', 'Scheduled', 1, 'Chest discomfort', 2);

INSERT INTO bills (bill_no, patient_id, appointment_id, service_details, total_amount, paid_amount, due_amount, payment_status, created_by) VALUES
('BILL-2026-0001', 1, 1, 'Consultation Fee (800) + CBC Blood Test (500)', 1300.00, 800.00, 500.00, 'Partly Paid', 6);

INSERT INTO payments (bill_id, amount, payment_method, received_by) VALUES
(1, 800.00, 'Cash', 6);