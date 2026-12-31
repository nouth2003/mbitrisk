# 🚨 CRITICAL: HTTPS REQUIRED FOR LOGIN

## Problem
Login failures show blank pages because POST data is lost during HTTP→HTTPS redirect.

## Root Cause
1. User accesses `http://localhost/` (HTTP)
2. Form submits POST to HTTP
3. Nginx redirects to HTTPS (301)
4. POST data stripped during redirect
5. PHP receives empty POST data
6. No login processing → blank page

## Solution
**Always access the site via HTTPS:**

### ✅ CORRECT URL:
```
https://localhost/
```

### ❌ INCORRECT URL:
```
http://localhost/
```

## Testing Instructions
1. Open browser
2. Go to `https://localhost/` (NOT http://localhost/)
3. Try login with wrong credentials
4. Should now show error message instead of blank page

## Browser Settings
- **Bookmark**: `https://localhost/`
- **Clear cache**: Remove HTTP bookmarks
- **Auto-redirect**: Configure browser to prefer HTTPS

## Technical Details
- Nginx config forces HTTPS redirect
- POST data lost during 301 redirect
- HTTPS works correctly with POST data
- All login functionality works via HTTPS

## Verification
Test with:
```bash
curl -k -X POST -d "user=admin&pass=wrong&submit=submit" https://localhost/
```

Should return login page with error message, not blank page.
