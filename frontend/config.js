// Lokal (XAMPP) memanggil folder backend. Di Vercel, /api.php diteruskan ke Railway oleh vercel.json.
window.API_URL = ['localhost', '127.0.0.1'].includes(location.hostname) ? '../backend/public/api.php' : 'api.php';
