const db = db.getSiblingDB("klinik_sehat_plus");

for (const col of ["users", "doctors", "registrations"]) {
  if (!db.getCollectionNames().includes(col)) {
    db.createCollection(col);
  }
}

db.users.createIndex({ nik_or_rm: 1 }, { unique: true });
db.registrations.createIndex({ doctor_id: 1, visit_date: 1, queue_number: 1 });

// Seed admin awal (password bcrypt dari schema.sql: Admin123!)
db.users.updateOne(
  { nik_or_rm: "ADMIN001" },
  {
    $setOnInsert: {
      nik_or_rm: "ADMIN001",
      name: "Petugas Klinik Sehat Plus",
      password_hash: "$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi",
      role: "admin",
      deleted_at: null,
      created_at: new Date()
    }
  },
  { upsert: true }
);

// Seed jadwal dokter awal jika belum ada data aktif
if (db.doctors.countDocuments({ deleted_at: null }) === 0) {
  db.doctors.insertOne({
    name: "dr. Ahmad Fauzi, Sp.PD",
    polyclinic: "Poli Umum",
    schedule_day: "Senin - Jumat",
    quota: 25,
    deleted_at: null,
    created_at: new Date()
  });
}
