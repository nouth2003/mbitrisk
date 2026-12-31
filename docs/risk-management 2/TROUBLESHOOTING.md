# manage_leaders.php VPS Troubleshooting Guide

## Problem
The `manage_leaders.php` page works on localhost but shows only loading on VPS.

## Diagnostic Steps

### 1. Run Test Scripts
Access these test scripts on your VPS to identify the issue:

- `db_test.php` - Tests database connection and basic queries
- `session_test.php` - Tests session configuration  
- `vps_optimize.php` - Checks VPS-specific optimizations

### 2. Check Error Logs
```bash
# Check PHP error log
tail -f /var/log/php_errors.log

# Check web server error log
tail -f /var/log/apache2/error.log
# or for Nginx:
tail -f /var/log/nginx/error.log
```

### 3. Common Issues and Solutions

#### Database Connection Issues
**Symptoms**: Long loading times, database connection errors
**Solutions**:
- Check database credentials in `config.php`
- Ensure database server is accessible from VPS
- Verify MySQL `max_connections` and `wait_timeout` settings
- Test with `mysql -h <hostname> -u <username> -p` from VPS

#### Session Configuration Issues
**Symptoms**: Session timeouts, authentication failures
**Solutions**:
- Check `session.save_path` is writable
- Verify cookie domain settings
- Consider using database session storage: `USE_DATABASE_FOR_SESSIONS = true`

#### Memory/Timeout Issues
**Symptoms**: Page loads partially or not at all
**Solutions**:
```php
// Add to top of manage_leaders.php or php.ini
ini_set('memory_limit', '512M');
ini_set('max_execution_time', 300);
set_time_limit(300);
```

#### File Permission Issues
**Symptoms**: File not found or permission denied errors
**Solutions**:
```bash
# Check permissions
ls -la includes/
# Fix permissions if needed
chmod 644 includes/*.php
chown www-data:www-data includes/*.php
```

### 4. VPS-Specific Optimizations

#### Database Optimization
```sql
-- Check MySQL settings
SHOW VARIABLES LIKE 'max_connections';
SHOW VARIABLES LIKE 'wait_timeout';
SHOW VARIABLES LIKE 'interactive_timeout';

-- Optimize for VPS
SET GLOBAL max_connections = 100;
SET GLOBAL wait_timeout = 60;
SET GLOBAL interactive_timeout = 60;
```

#### PHP Configuration
Add to `php.ini` or `.htaccess`:
```ini
memory_limit = 512M
max_execution_time = 300
max_input_time = 300
post_max_size = 32M
upload_max_filesize = 32M
```

#### Session Storage
Consider using Redis for session storage on VPS:
```ini
session.save_handler = redis
session.save_path = "tcp://127.0.0.1:6379"
```

### 5. Monitoring

#### Resource Monitoring
```bash
# Check system resources
top
htop
free -h
df -h

# Check database connections
mysql -e "SHOW PROCESSLIST;"
```

#### Network Monitoring
```bash
# Test database connectivity
telnet <db-host> 3306
ping <db-host>

# Check web server response time
curl -w "@curl-format.txt" -o /dev/null -s "http://your-vps-domain/governance/manage_leaders.php"
```

### 6. Debugging manage_leaders.php

The updated `manage_leaders.php` now includes:
- Error logging to track execution flow
- Try-catch blocks for database operations
- Time limit extensions
- Detailed error messages

Check the error logs after accessing the page to see exactly where it fails.

### 7. Quick Fixes to Try

1. **Increase PHP limits**:
   ```php
   // Add at top of manage_leaders.php
   ini_set('memory_limit', '512M');
   set_time_limit(300);
   ```

2. **Disable HTTPS enforcement temporarily**:
   Comment out the HTTPS enforcement code in `header.php` lines 55-97

3. **Test with minimal includes**:
   Create a test version with only essential includes

4. **Check database connection speed**:
   Run `vps_optimize.php` to measure query performance

### 8. When to Contact Support

If none of these solutions work, collect this information:
- Error logs from PHP and web server
- Output from all three test scripts
- VPS resource usage during page load
- Database connection test results
- Network latency tests to database

## Files Modified
- `manage_leaders.php` - Added error handling and debugging
- Created test scripts for diagnostics

## Next Steps
1. Run the diagnostic scripts
2. Check error logs
3. Apply relevant fixes based on findings
4. Monitor performance after changes
