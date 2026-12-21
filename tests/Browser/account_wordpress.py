"""Disposable upstream WordPress and MySQL, reachable only on the internal test network."""

import json
import secrets
import time

WP = "wordpress@sha256:30bff39330d1693b0ce13d32fc9b7bb67193064f040b7d60d3494e136fa599d4"
MYSQL = "mysql@sha256:b3b90af2a6552ae30c266fdb7d5dd55f3afb72404bb78d37fe8a23eb857fd3fb"


class WordPress:
    def __init__(self, container, docker):
        self.docker = docker
        password = secrets.token_hex(24)
        mysql = container(
            "wpdb",
            MYSQL,
            "docker-entrypoint.sh",
            ["mysqld"],
            env={
                "MYSQL_DATABASE": "wordpress",
                "MYSQL_USER": "pilot",
                "MYSQL_PASSWORD": password,
                "MYSQL_ROOT_PASSWORD": secrets.token_hex(24),
            },
        )
        for _ in range(90):
            if (
                docker(
                    "exec",
                    mysql,
                    "sh",
                    "-c",
                    'MYSQL_PWD="$MYSQL_PASSWORD" mysql -h127.0.0.1 -upilot wordpress -Nse "select 1" 2>/dev/null || :',
                )
                == "1"
            ):
                break
            time.sleep(1)
        else:
            raise RuntimeError("MySQL did not start")
        self.container = container(
            "wordpress.test",
            WP,
            "docker-entrypoint.sh",
            ["apache2-foreground"],
            env={
                "WORDPRESS_DB_HOST": "wpdb",
                "WORDPRESS_DB_NAME": "wordpress",
                "WORDPRESS_DB_USER": "pilot",
                "WORDPRESS_DB_PASSWORD": password,
                "WORDPRESS_CONFIG_EXTRA": "define('WP_ENVIRONMENT_TYPE','local');define('DISABLE_WP_CRON',true);define('WP_HTTP_BLOCK_EXTERNAL',true);",
            },
        )
        for _ in range(60):
            if docker("exec", self.container, "sh", "-c", "test -s wp-config.php && echo ready || :"):
                break
            time.sleep(0.5)
        else:
            raise RuntimeError("WordPress did not start")

    def php(self, script):
        return self.docker(
            "exec", "-u", "www-data", self.container, "php", "-r", '$_SERVER["HTTP_HOST"]="wordpress.test";' + script
        )

    def install(self):
        password = self.php("""
            define('WP_INSTALLING',true);
            require 'wp-load.php';
            require_once ABSPATH.'wp-admin/includes/upgrade.php';
            $site=wp_install('QA','pilot','pilot@example.test',false,'',wp_generate_password(32));
            update_option('permalink_structure','/%postname%/');
            $pair=WP_Application_Passwords::create_new_application_password($site['user_id'],['name'=>'GEOFlow']);
            echo $pair[0];
        """)
        assert len(password) == 24 and password.isalnum()
        return password

    def posts(self):
        return json.loads(
            self.php("""
            require 'wp-load.php';
            $rows=[];
            foreach (get_posts(['post_status'=>'any','numberposts'=>-1]) as $p) {
                $rows[]=[$p->post_name,$p->post_title,$p->post_status,str_contains($p->post_content,'Verified fixture content.')];
            }
            echo json_encode($rows);
        """)
        )

    def reset(self):
        self.php("""
            require 'wp-load.php';
            foreach (get_posts(['post_status'=>'any','numberposts'=>-1]) as $p) wp_delete_post($p->ID,true);
        """)
