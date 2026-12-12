
## Authentication Endpoints

| Method | Endpoint | Keterangan | Auth |
|---|---|---|---|
| POST | `/auth/register` | Registrasi pengguna baru | Tidak |
| POST | `/auth/login` | Login dan memperoleh token | Tidak |
| POST | `/auth/logout` | Mencabut token aktif | Ya |

Rate limit:
- Register: 3 request per menit.
- Login: 5 request per menit.

### Register

Request:

```json
{
  "name": "Budi",
  "email": "budi@example.com",
  "password": "password123",
  "password_confirmation": "password123"
}
```

Response berhasil (`201 Created`):

```json
{
  "message": "Registrasi Berhasil",
  "user": {
    "id": 1,
    "name": "Budi",
    "email": "budi@example.com"
  }
}
```

Registrasi tidak langsung memberikan token. Pengguna harus melakukan login setelah berhasil mendaftar.

Validasi:
- `name`: wajib, string, maksimal 255 karakter.
- `email`: wajib, format email valid, unik di tabel users.
- `password`: wajib, minimal 8 karakter dan harus cocok dengan `password_confirmation`.

### Login

Request:

```json
{
  "email": "budi@example.com",
  "password": "password123"
}
```

Response berhasil (`200 OK`):

```json
{
  "message": "Login Berhasil",
  "user": {
    "id": 1,
    "name": "Budi",
    "email": "budi@example.com"
  },
  "token": "<personal-access-token>"
}
```

Simpan token dengan aman. Gunakan token tersebut pada header `Authorization: Bearer <token>` untuk mengakses endpoint yang membutuhkan autentikasi.

Jika email atau password salah, API mengembalikan error validasi (`422 Unprocessable Entity`).

### Logout

Request:

`POST /auth/logout`

Header:

`Authorization: Bearer <token>`

Response berhasil (`200 OK`):

```json
{
  "message": "Logout Berhasil"
}
```

Logout mencabut token aktif yang digunakan pada request tersebut.

## Ketentuan Umum

Seluruh endpoint bisnis di bawah ini berada di bawah prefix `/api`.

- Autentikasi: `auth:sanctum`. Sertakan header `Authorization: Bearer <token>`.
- Header yang disarankan: `Accept: application/json` dan `Content-Type: application/json`.
- Respons sukses menggunakan format `{ "message": string, "data": ... }` sesuai controller masing-masing.
- Implementasi tidak memakai Form Request maupun API Resource. Respons `data` adalah serialisasi langsung model Eloquent (termasuk `created_at`, `updated_at`, dan `user_id` bila ada di model).
- Semua kueri data dibatasi ke pengguna terautentikasi. Data milik pengguna lain menghasilkan `404 Not Found`, bukan `403`.
- Format waktu: `created_at`, `updated_at`, `deadline`, dan `date` diserialisasi sebagai string ISO 8601 (contoh `2026-11-02T10:00:00.000000Z`, zona waktu aplikasi `UTC`). Kolom `time` seperti `start_time` dan `end_time` diserialisasi sebagai `HH:MM`.

Format error umum:

```json
{
  "message": "Validasi gagal.",
  "errors": {
    "field": ["Pesan validasi."]
  }
}
```

- `401 Unauthorized`: `{ "message": "Unauthenticated." }`
- `404 Not Found`: `{ "message": "Data atau endpoint tidak ditemukan." }`
- `422 Unprocessable Entity`: format `message` + `errors` seperti di atas.
- `500 Internal Server Error`: `{ "message": "Terjadi kesalahan pada server." }`

## Courses API

| Method | Endpoint | Keterangan | Auth |
|---|---|---|---|
| GET | `/courses` | Daftar mata kuliah milik pengguna | Ya |
| POST | `/courses` | Membuat mata kuliah | Ya |
| GET | `/courses/{course}` | Detail mata kuliah | Ya |
| PUT | `/courses/{course}` | Memperbarui mata kuliah | Ya |
| PATCH | `/courses/{course}` | Memperbarui mata kuliah | Ya |
| DELETE | `/courses/{course}` | Menghapus mata kuliah | Ya |

Objek Course:

```json
{
  "id": 1,
  "user_id": 1,
  "name": "Pemrograman Web",
  "code": "WEB101",
  "credits": 3,
  "created_at": "2026-10-13T08:10:00.000000Z",
  "updated_at": "2026-10-13T08:10:00.000000Z"
}
```

### List Courses

`GET /courses`

Mengambil seluruh mata kuliah milik pengguna terautentikasi, diurutkan berdasarkan pembuatan terbaru (`latest()`).

Response berhasil (`200 OK`):

```json
{
  "message": "Daftar mata kuliah berhasil diambil.",
  "data": [
    {
      "id": 1,
      "user_id": 1,
      "name": "Pemrograman Web",
      "code": "WEB101",
      "credits": 3,
      "created_at": "2026-10-13T08:10:00.000000Z",
      "updated_at": "2026-10-13T08:10:00.000000Z"
    }
  ]
}
```

### Create Course

`POST /courses`

Request body:

| Field | Tipe | Wajib | Aturan validasi |
|---|---|---|---|
| `name` | string | Ya | Maksimal 255 karakter. |
| `code` | string | Ya | Maksimal 50 karakter, unik per `user_id` pengguna. |
| `credits` | integer | Ya | Minimal 1, maksimal 6. |

Field `user_id` di body diabaikan; kepemilikan selalu memakai pengguna terautentikasi.

Contoh request:

```json
{
  "name": "Pemrograman Web",
  "code": "WEB101",
  "credits": 3
}
```

Response berhasil (`201 Created`):

```json
{
  "message": "Mata kuliah berhasil dibuat.",
  "data": {
    "id": 1,
    "user_id": 1,
    "name": "Pemrograman Web",
    "code": "WEB101",
    "credits": 3,
    "created_at": "2026-10-13T08:10:00.000000Z",
    "updated_at": "2026-10-13T08:10:00.000000Z"
  }
}
```

Validation error (`422 Unprocessable Entity`):

```json
{
  "message": "Validasi gagal.",
  "errors": {
    "name": ["The name field is required."]
  }
}
```

Catatan: kode yang sama boleh dipakai pengguna berbeda. Kode duplikat untuk pengguna yang sama menghasilkan error pada field `code`.

### Show Course

`GET /courses/{course}`

Path parameter:

| Parameter | Tipe | Keterangan |
|---|---|---|
| `course` | integer | ID mata kuliah milik pengguna. |

Response berhasil (`200 OK`):

```json
{
  "message": "Detail mata kuliah berhasil diambil.",
  "data": {
    "id": 1,
    "user_id": 1,
    "name": "Pemrograman Web",
    "code": "WEB101",
    "credits": 3,
    "created_at": "2026-10-13T08:10:00.000000Z",
    "updated_at": "2026-10-13T08:10:00.000000Z"
  }
}
```

Jika ID tidak ada atau bukan milik pengguna: `404 Not Found`.

### Update Course (PUT dan PATCH)

`PUT /courses/{course}` dan `PATCH /courses/{course}` memakai handler yang sama.

Request body (semua field opsional):

| Field | Tipe | Wajib | Aturan validasi |
|---|---|---|---|
| `name` | string | Tidak | Jika dikirim, wajib dan maksimal 255 karakter. |
| `code` | string | Tidak | Jika dikirim, wajib, maksimal 50 karakter, unik per `user_id` dan mengabaikan kode course saat ini. |
| `credits` | integer | Tidak | Jika dikirim, wajib, minimal 1, maksimal 6. |

Perilaku PUT dan PATCH identik: keduanya melakukan update parsial karena aturan memakai `sometimes` dan hanya field yang dikirim yang divalidasi serta diperbarui. Field yang tidak dikirim tidak berubah.

Contoh request:

```json
{
  "name": "Pemrograman Web Lanjut"
}
```

Response berhasil (`200 OK`):

```json
{
  "message": "Mata kuliah berhasil diperbarui.",
  "data": {
    "id": 1,
    "user_id": 1,
    "name": "Pemrograman Web Lanjut",
    "code": "WEB101",
    "credits": 3,
    "created_at": "2026-10-13T08:10:00.000000Z",
    "updated_at": "2026-10-13T08:20:00.000000Z"
  }
}
```

Catatan: respons memakai `$course->fresh()`, sehingga `updated_at` mencerminkan waktu setelah update.

### Delete Course

`DELETE /courses/{course}`

Response berhasil (`200 OK`):

```json
{
  "message": "Mata kuliah berhasil dihapus."
}
```

Catatan: foreign key `tasks.course_id` memakai `cascadeOnDelete`, sehingga seluruh tugas pada mata kuliah tersebut ikut terhapus.

## Tasks API

| Method | Endpoint | Keterangan | Auth |
|---|---|---|---|
| GET | `/tasks` | Daftar tugas milik pengguna | Ya |
| POST | `/tasks` | Membuat tugas | Ya |
| GET | `/tasks/{task}` | Detail tugas | Ya |
| PUT | `/tasks/{task}` | Memperbarui tugas | Ya |
| PATCH | `/tasks/{task}` | Memperbarui tugas | Ya |
| DELETE | `/tasks/{task}` | Menghapus tugas | Ya |

Objek Task:

```json
{
  "id": 10,
  "user_id": 1,
  "course_id": 1,
  "title": "Tugas API",
  "description": null,
  "deadline": "2026-11-02T10:00:00.000000Z",
  "priority": "medium",
  "status": "pending",
  "estimated_duration_minutes": null,
  "created_at": "2026-10-13T08:10:00.000000Z",
  "updated_at": "2026-10-13T08:10:00.000000Z",
  "course": {
    "id": 1,
    "name": "Pemrograman Web",
    "code": "WEB101"
  }
}
```

Field `course` disertakan pada endpoint list, detail, create, dan update dengan relasi `course:id,name,code`.

### List Tasks

`GET /tasks`

Mengambil seluruh tugas milik pengguna, diurutkan berdasarkan pembuatan terbaru (`latest()`), beserta relasi `course` (`id`, `name`, `code`).

Response berhasil (`200 OK`):

```json
{
  "message": "Daftar tugas berhasil diambil.",
  "data": [
    {
      "id": 10,
      "user_id": 1,
      "course_id": 1,
      "title": "Tugas API",
      "description": null,
      "deadline": "2026-11-02T10:00:00.000000Z",
      "priority": "medium",
      "status": "pending",
      "estimated_duration_minutes": null,
      "created_at": "2026-10-13T08:10:00.000000Z",
      "updated_at": "2026-10-13T08:10:00.000000Z",
      "course": {
        "id": 1,
        "name": "Pemrograman Web",
        "code": "WEB101"
      }
    }
  ]
}
```

### Create Task

`POST /tasks`

Request body:

| Field | Tipe | Wajib | Aturan validasi |
|---|---|---|---|
| `course_id` | integer | Ya | Harus ID course yang dimiliki pengguna terautentikasi. |
| `title` | string | Ya | Maksimal 255 karakter. Di-`trim` sebelum disimpan. Unik per `user_id` + `course_id` tanpa membedakan huruf besar/kecil dan spasi tepi. |
| `description` | string | Tidak | Nullable. |
| `deadline` | date | Ya | Harus dapat diparse sebagai tanggal/waktu (validator `date`). |
| `priority` | string | Tidak | Jika dikirim, salah satu: `low`, `medium`, `high`. Default database `medium`. |
| `status` | string | Tidak | Jika dikirim, salah satu: `pending`, `in_progress`, `completed`. Default database `pending`. |
| `estimated_duration_minutes` | integer | Tidak | Nullable. Jika diisi, minimal 15 dan maksimal 480. Default `null`. |

Contoh request:

```json
{
  "course_id": 1,
  "title": "Tugas API",
  "description": "Membuat endpoint CRUD",
  "deadline": "2026-11-02 10:00:00",
  "priority": "high",
  "status": "pending",
  "estimated_duration_minutes": 90
}
```

Response berhasil (`201 Created`):

```json
{
  "message": "Tugas berhasil dibuat.",
  "data": {
    "id": 10,
    "user_id": 1,
    "course_id": 1,
    "title": "Tugas API",
    "description": "Membuat endpoint CRUD",
    "deadline": "2026-11-02T10:00:00.000000Z",
    "priority": "high",
    "status": "pending",
    "estimated_duration_minutes": 90,
    "created_at": "2026-10-13T08:10:00.000000Z",
    "updated_at": "2026-10-13T08:10:00.000000Z",
    "course": {
      "id": 1,
      "name": "Pemrograman Web",
      "code": "WEB101"
    }
  }
}
```

Validation/error responses:

- `course_id` milik pengguna lain atau tidak ada: `422`, error pada `errors.course_id`.
- `priority` atau `status` di luar daftar: `422`, error pada field terkait.
- `estimated_duration_minutes` di luar 15-480: `422`.
- Judul duplikat pada course yang sama (setelah trim, case-insensitive): `422` dengan pesan pada `errors.title`: `"Judul tugas sudah digunakan untuk mata kuliah ini."`

Contoh error judul duplikat:

```json
{
  "message": "Validasi gagal.",
  "errors": {
    "title": ["Judul tugas sudah digunakan untuk mata kuliah ini."]
  }
}
```

### Show Task

`GET /tasks/{task}`

Path parameter:

| Parameter | Tipe | Keterangan |
|---|---|---|
| `task` | integer | ID tugas milik pengguna. |

Response berhasil (`200 OK`):

```json
{
  "message": "Detail tugas berhasil diambil.",
  "data": {
    "id": 10,
    "user_id": 1,
    "course_id": 1,
    "title": "Tugas API",
    "description": null,
    "deadline": "2026-11-02T10:00:00.000000Z",
    "priority": "medium",
    "status": "pending",
    "estimated_duration_minutes": null,
    "created_at": "2026-10-13T08:10:00.000000Z",
    "updated_at": "2026-10-13T08:10:00.000000Z",
    "course": {
      "id": 1,
      "name": "Pemrograman Web",
      "code": "WEB101"
    }
  }
}
```

Jika ID tidak ada atau bukan milik pengguna: `404 Not Found`.

### Update Task (PUT dan PATCH)

`PUT /tasks/{task}` dan `PATCH /tasks/{task}` memakai handler yang sama.

Request body (semua field opsional):

| Field | Tipe | Wajib | Aturan validasi |
|---|---|---|---|
| `course_id` | integer | Tidak | Jika dikirim, wajib dan harus course milik pengguna. |
| `title` | string | Tidak | Jika dikirim, wajib, maksimal 255 karakter, di-`trim`, unik per `user_id` + `course_id` (mengabaikan tugas itu sendiri). |
| `description` | string/null | Tidak | Nullable. |
| `deadline` | date | Tidak | Jika dikirim, wajib dan valid. |
| `priority` | string | Tidak | Jika dikirim, salah satu: `low`, `medium`, `high`. |
| `status` | string | Tidak | Jika dikirim, salah satu: `pending`, `in_progress`, `completed`. |
| `estimated_duration_minutes` | integer/null | Tidak | Jika dikirim, nullable, minimal 15, maksimal 480. Mengirim `null` mengosongkan nilai. |

Perilaku PUT dan PATCH identik: update parsial karena semua aturan memakai `sometimes`. Field yang tidak dikirim tidak berubah. Jika `course_id` atau `title` tidak dikirim, validasi judul unik memakai nilai lama yang bersangkutan.

Contoh request:

```json
{
  "status": "in_progress",
  "estimated_duration_minutes": 120
}
```

Response berhasil (`200 OK`):

```json
{
  "message": "Tugas berhasil diperbarui.",
  "data": {
    "id": 10,
    "user_id": 1,
    "course_id": 1,
    "title": "Tugas API",
    "description": null,
    "deadline": "2026-11-02T10:00:00.000000Z",
    "priority": "medium",
    "status": "in_progress",
    "estimated_duration_minutes": 120,
    "created_at": "2026-10-13T08:10:00.000000Z",
    "updated_at": "2026-10-13T08:20:00.000000Z",
    "course": {
      "id": 1,
      "name": "Pemrograman Web",
      "code": "WEB101"
    }
  }
}
```

Catatan: `user_id` tidak termasuk field yang dapat diubah; mengirim `user_id` di body diabaikan.

### Delete Task

`DELETE /tasks/{task}`

Response berhasil (`200 OK`):

```json
{
  "message": "Tugas berhasil dihapus."
}
```

## Workload Analysis API

`GET /analysis/workload`

Mengambil ringkasan beban kuliah pengguna terautentikasi. Tidak ada path, query, maupun body parameter.

Response berhasil (`200 OK`):

```json
{
  "message": "Analisis beban kuliah berhasil.",
  "data": {
    "total_courses": 3,
    "pending_tasks": 4,
    "in_progress_tasks": 2,
    "completed_tasks": 5,
    "overdue_tasks": 1
  }
}
```

Definisi setiap field:

| Field | Tipe | Keterangan |
|---|---|---|
| `total_courses` | integer | Jumlah seluruh course milik pengguna. |
| `pending_tasks` | integer | Jumlah task dengan `status = pending`. |
| `in_progress_tasks` | integer | Jumlah task dengan `status = in_progress`. |
| `completed_tasks` | integer | Jumlah task dengan `status = completed`. |
| `overdue_tasks` | integer | Jumlah task dengan `status != completed` dan `deadline < now()`. |

Catatan: perbandingan overdue memakai waktu saat ini secara penuh (bukan awal hari) dan zona waktu aplikasi `UTC`.

## Deadline Risk Analysis API

`GET /analysis/deadline-risk`

Mengambil daftar task yang belum selesai (`status != completed`) milik pengguna, diurutkan berdasarkan `deadline` menaik. Tidak ada path, query, maupun body parameter.

Response berhasil (`200 OK`):

```json
{
  "message": "Analisis risiko deadline berhasil.",
  "data": [
    {
      "id": 10,
      "title": "Tugas API",
      "deadline": "2026-11-02T10:00:00.000000Z",
      "status": "pending",
      "days_left": 1,
      "risk": "high"
    }
  ]
}
```

Setiap item berisi:

| Field | Tipe | Keterangan |
|---|---|---|
| `id` | integer | ID task. |
| `title` | string | Judul task. |
| `deadline` | string | Deadline dalam ISO 8601. |
| `status` | string | Status task. |
| `days_left` | integer | Selisih hari kalender (berbasis awal hari) antara hari ini dan deadline. Dapat bernilai negatif untuk deadline yang sudah lewat. |
| `risk` | string | `overdue`, `high`, atau `low`. |

Aturan klasifikasi `risk` berdasarkan implementasi:

- `overdue`: `deadline` sudah lewat waktu (`isPast()`).
- `high`: belum lewat dan `days_left <= 2`.
- `low`: selain kondisi di atas.

Catatan: task yang deadline-nya hari ini tetapi jamnya belum lewat akan memiliki `days_left = 0` dan `risk = high`. Jika jam deadline pada hari ini sudah lewat, nilainya `overdue`.

## Weekly Availability API

| Method | Endpoint | Keterangan | Auth |
|---|---|---|---|
| GET | `/availability/weekly` | Daftar ketersediaan mingguan | Ya |
| POST | `/availability/weekly` | Membuat ketersediaan mingguan | Ya |
| PATCH | `/availability/weekly/{id}` | Memperbarui ketersediaan mingguan | Ya |
| DELETE | `/availability/weekly/{id}` | Menghapus ketersediaan mingguan | Ya |

Objek WeeklyAvailability:

```json
{
  "id": 1,
  "user_id": 1,
  "day_of_week": 1,
  "start_time": "19:00",
  "end_time": "21:00",
  "created_at": "2026-10-18T00:40:00.000000Z",
  "updated_at": "2026-10-18T00:40:00.000000Z"
}
```

`day_of_week` memakai nomor hari ISO: Senin = 1 sampai Minggu = 7.

### List Weekly Availability

`GET /availability/weekly`

Mengambil seluruh ketersediaan mingguan milik pengguna, diurutkan berdasarkan `day_of_week` lalu `start_time` menaik.

Response berhasil (`200 OK`):

```json
{
  "message": "Weekly Availability Retrivied Successfully",
  "data": [
    {
      "id": 1,
      "user_id": 1,
      "day_of_week": 1,
      "start_time": "19:00",
      "end_time": "21:00",
      "created_at": "2026-10-18T00:40:00.000000Z",
      "updated_at": "2026-10-18T00:40:00.000000Z"
    }
  ]
}
```

Catatan: teks `message` di atas dikutip persis dari implementasi, termasuk ejaan "Retrivied".

### Create Weekly Availability

`POST /availability/weekly`

Request body:

| Field | Tipe | Wajib | Aturan validasi |
|---|---|---|---|
| `day_of_week` | integer | Ya | Antara 1 sampai 7 (ISO: Senin=1, Minggu=7). |
| `start_time` | string | Ya | Format `H:i` (contoh `19:00`). |
| `end_time` | string | Ya | Format `H:i` dan harus setelah `start_time` (`after:start_time`). |

Contoh request:

```json
{
  "day_of_week": 1,
  "start_time": "19:00",
  "end_time": "21:00"
}
```

Response berhasil (`201 Created`):

```json
{
  "message": "Weekly availability created successfully",
  "data": {
    "id": 1,
    "user_id": 1,
    "day_of_week": 1,
    "start_time": "19:00",
    "end_time": "21:00",
    "created_at": "2026-10-18T00:40:00.000000Z",
    "updated_at": "2026-10-18T00:40:00.000000Z"
  }
}
```

Validation error (`422 Unprocessable Entity`):

```json
{
  "message": "Validasi gagal.",
  "errors": {
    "end_time": ["The end time field must be a date after start time."]
  }
}
```

Catatan: tidak ada validasi tumpang-tindih antar slot maupun duplikasi pada implementasi.

### Update Weekly Availability

`PATCH /availability/weekly/{id}`

Hanya tersedia method `PATCH` (tidak ada route `PUT`).

Path parameter:

| Parameter | Tipe | Keterangan |
|---|---|---|
| `id` | integer | ID ketersediaan mingguan milik pengguna. |

Request body: seluruh field wajib, dengan aturan yang sama seperti create.

| Field | Tipe | Wajib | Aturan validasi |
|---|---|---|---|
| `day_of_week` | integer | Ya | Antara 1 sampai 7. |
| `start_time` | string | Ya | Format `H:i`. |
| `end_time` | string | Ya | Format `H:i` dan setelah `start_time`. |

Berbeda dengan Courses/Tasks, endpoint ini bukan update parsial. Field yang tidak dikirim akan gagal validasi.

Contoh request:

```json
{
  "day_of_week": 2,
  "start_time": "18:00",
  "end_time": "20:00"
}
```

Response berhasil (`200 OK`):

```json
{
  "message": "Weekly availability updated successfully.",
  "data": {
    "id": 1,
    "user_id": 1,
    "day_of_week": 2,
    "start_time": "18:00",
    "end_time": "20:00",
    "created_at": "2026-10-18T00:40:00.000000Z",
    "updated_at": "2026-10-18T00:50:00.000000Z"
  }
}
```

Jika ID tidak ada atau bukan milik pengguna: `404 Not Found`.

### Delete Weekly Availability

`DELETE /availability/weekly/{id}`

Response berhasil (`200 OK`):

```json
{
  "message": "Weekly availability deleted successfully."
}
```

## Availability Exceptions API

| Method | Endpoint | Keterangan | Auth |
|---|---|---|---|
| GET | `/availability/exceptions` | Daftar pengecualian ketersediaan | Ya |
| POST | `/availability/exceptions` | Membuat pengecualian ketersediaan | Ya |
| PATCH | `/availability/exceptions/{id}` | Memperbarui pengecualian ketersediaan | Ya |
| DELETE | `/availability/exceptions/{id}` | Menghapus pengecualian ketersediaan | Ya |

Objek AvailabilityException:

```json
{
  "id": 1,
  "user_id": 1,
  "date": "2026-11-02T00:00:00.000000Z",
  "start_time": "09:00",
  "end_time": "12:00",
  "type": "extra_available",
  "reason": "Belajar tambahan",
  "created_at": "2026-10-18T01:00:00.000000Z",
  "updated_at": "2026-10-18T01:00:00.000000Z"
}
```

Nilai `type`:

- `unavailable`: mengurangi ketersediaan.
- `extra_available`: menambah ketersediaan.

### List Availability Exceptions

`GET /availability/exceptions`

Mengambil seluruh pengecualian milik pengguna, diurutkan berdasarkan `date` menaik.

Response berhasil (`200 OK`):

```json
{
  "message": "Availability exceptions retrieved successfully.",
  "data": [
    {
      "id": 1,
      "user_id": 1,
      "date": "2026-11-02T00:00:00.000000Z",
      "start_time": null,
      "end_time": null,
      "type": "unavailable",
      "reason": "Acara keluarga",
      "created_at": "2026-10-18T01:00:00.000000Z",
      "updated_at": "2026-10-18T01:00:00.000000Z"
    }
  ]
}
```

Catatan: meskipun input `date` berformat `Y-m-d`, output JSON diserialisasi lewat cast `date` sehingga tampil sebagai string ISO 8601 tengah malam UTC.

### Create Availability Exception

`POST /availability/exceptions`

Request body:

| Field | Tipe | Wajib | Aturan validasi |
|---|---|---|---|
| `date` | string | Ya | Format `Y-m-d` (contoh `2026-11-02`). |
| `type` | string | Ya | Salah satu: `unavailable`, `extra_available`. |
| `reason` | string | Tidak | Nullable, maksimal 255 karakter. |
| `start_time` | string | Bergantung `type` | Format `H:i`. Wajib jika `type = extra_available`. Untuk `type = unavailable` nullable. |
| `end_time` | string | Bergantung `type` | Format `H:i`. Wajib jika `type = extra_available`. Untuk `type = unavailable` nullable, tetapi bila `start_time` dan `end_time` sama-sama diisi, harus setelah `start_time`. |

Untuk `type = extra_available`, `end_time` selalu divalidasi harus setelah `start_time`.

Contoh request `extra_available`:

```json
{
  "date": "2026-11-03",
  "type": "extra_available",
  "start_time": "09:00",
  "end_time": "12:00",
  "reason": "Belajar tambahan"
}
```

Response berhasil (`201 Created`):

```json
{
  "message": "Availability exception created successfully.",
  "data": {
    "id": 1,
    "user_id": 1,
    "date": "2026-11-03T00:00:00.000000Z",
    "start_time": "09:00",
    "end_time": "12:00",
    "type": "extra_available",
    "reason": "Belajar tambahan",
    "created_at": "2026-10-18T01:00:00.000000Z",
    "updated_at": "2026-10-18T01:00:00.000000Z"
  }
}
```

Contoh request `unavailable` penuh sehari:

```json
{
  "date": "2026-11-02",
  "type": "unavailable",
  "reason": "Acara keluarga"
}
```

Response berhasil (`201 Created`):

```json
{
  "message": "Availability exception created successfully.",
  "data": {
    "id": 2,
    "user_id": 1,
    "date": "2026-11-02T00:00:00.000000Z",
    "start_time": null,
    "end_time": null,
    "type": "unavailable",
    "reason": "Acara keluarga",
    "created_at": "2026-10-18T01:01:00.000000Z",
    "updated_at": "2026-10-18T01:01:00.000000Z"
  }
}
```

Validation/error responses:

- `type = extra_available` tanpa `start_time`/`end_time`: `422`, error pada kedua field.
- `date` bukan format `Y-m-d`: `422`, error pada `date`.
- `type` di luar daftar: `422`, error pada `type`.
- `reason` lebih dari 255 karakter: `422`.
- `end_time` tidak setelah `start_time` (saat divalidasi): `422`, error pada `end_time`.

Catatan: pengecualian `unavailable` dengan `start_time` dan `end_time` sama-sama `null` diperlakukan sebagai tidak tersedia sehari penuh oleh `AvailableSlotService`. Pengecualian `unavailable` dengan kedua waktu terisi mengurangi slot pada rentang tersebut. Tidak ada validasi tumpang-tindih atau duplikasi tanggal pada endpoint ini.

### Update Availability Exception

`PATCH /availability/exceptions/{id}`

Hanya tersedia method `PATCH` (tidak ada route `PUT`).

Path parameter:

| Parameter | Tipe | Keterangan |
|---|---|---|
| `id` | integer | ID pengecualian milik pengguna. |

Request body: aturan sama seperti create, dan `date` serta `type` tetap wajib. Endpoint ini bukan update parsial; mengirim sebagian field saja akan gagal validasi.

Contoh request:

```json
{
  "date": "2026-11-02",
  "type": "unavailable",
  "start_time": "13:00",
  "end_time": "15:00",
  "reason": "Rapat"
}
```

Response berhasil (`200 OK`):

```json
{
  "message": "Availability exception updated successfully.",
  "data": {
    "id": 1,
    "user_id": 1,
    "date": "2026-11-02T00:00:00.000000Z",
    "start_time": "13:00",
    "end_time": "15:00",
    "type": "unavailable",
    "reason": "Rapat",
    "created_at": "2026-10-18T01:00:00.000000Z",
    "updated_at": "2026-10-18T01:10:00.000000Z"
  }
}
```

Jika ID tidak ada atau bukan milik pengguna: `404 Not Found`.

Catatan: validasi `end_time` bergantung pada nilai `type` yang dikirim di request, bukan nilai `type` yang tersimpan.

### Delete Availability Exception

`DELETE /availability/exceptions/{id}`

Response berhasil (`200 OK`):

```json
{
  "message": "Availability exception deleted successfully."
}
```
