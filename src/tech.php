<?php
declare(strict_types=1);

/*
 * Technologies recognised from manifests and infrastructure files.
 * Each rule: [manifest file regex, needle regex (in the file's text), name, category].
 */
const TECH_RULES = [
    // JavaScript / TypeScript (package.json dependencies)
    ['~package\.json$~', '~"next"\s*:~', 'Next.js', 'framework'],
    ['~package\.json$~', '~"react"\s*:~', 'React', 'framework'],
    ['~package\.json$~', '~"react-native"\s*:~', 'React Native', 'framework'],
    ['~package\.json$~', '~"vue"\s*:~', 'Vue', 'framework'],
    ['~package\.json$~', '~"nuxt3?"\s*:~', 'Nuxt', 'framework'],
    ['~package\.json$~', '~"@angular/core"\s*:~', 'Angular', 'framework'],
    ['~package\.json$~', '~"svelte"\s*:~', 'Svelte', 'framework'],
    ['~package\.json$~', '~"@sveltejs/kit"\s*:~', 'SvelteKit', 'framework'],
    ['~package\.json$~', '~"astro"\s*:~', 'Astro', 'framework'],
    ['~package\.json$~', '~"solid-js"\s*:~', 'Solid', 'framework'],
    ['~package\.json$~', '~"express"\s*:~', 'Express', 'framework'],
    ['~package\.json$~', '~"@nestjs/core"\s*:~', 'NestJS', 'framework'],
    ['~package\.json$~', '~"fastify"\s*:~', 'Fastify', 'framework'],
    ['~package\.json$~', '~"koa"\s*:~', 'Koa', 'framework'],
    ['~package\.json$~', '~"hono"\s*:~', 'Hono', 'framework'],
    ['~package\.json$~', '~"electron"\s*:~', 'Electron', 'framework'],
    ['~package\.json$~', '~"@tauri-apps/api"\s*:~', 'Tauri', 'framework'],
    ['~package\.json$~', '~"typescript"\s*:~', 'TypeScript', 'language'],
    ['~package\.json$~', '~"(@prisma/client|prisma)"\s*:~', 'Prisma', 'data'],
    ['~package\.json$~', '~"typeorm"\s*:~', 'TypeORM', 'data'],
    ['~package\.json$~', '~"mongoose"\s*:~', 'Mongoose', 'data'],
    ['~package\.json$~', '~"sequelize"\s*:~', 'Sequelize', 'data'],
    ['~package\.json$~', '~"drizzle-orm"\s*:~', 'Drizzle', 'data'],
    ['~package\.json$~', '~"(graphql|@apollo/server|@apollo/client)"\s*:~', 'GraphQL', 'api'],
    ['~package\.json$~', '~"@trpc/server"\s*:~', 'tRPC', 'api'],
    ['~package\.json$~', '~"(redux|@reduxjs/toolkit)"\s*:~', 'Redux', 'framework'],
    ['~package\.json$~', '~"zustand"\s*:~', 'Zustand', 'framework'],
    ['~package\.json$~', '~"@tanstack/react-query"\s*:~', 'TanStack Query', 'framework'],
    ['~package\.json$~', '~"tailwindcss"\s*:~', 'Tailwind CSS', 'ui'],
    ['~package\.json$~', '~"vite"\s*:~', 'Vite', 'build'],
    ['~package\.json$~', '~"webpack"\s*:~', 'webpack', 'build'],
    ['~package\.json$~', '~"turbo"\s*:~', 'Turborepo', 'build'],
    ['~package\.json$~', '~"jest"\s*:~', 'Jest', 'testing'],
    ['~package\.json$~', '~"vitest"\s*:~', 'Vitest', 'testing'],
    ['~package\.json$~', '~"cypress"\s*:~', 'Cypress', 'testing'],
    ['~package\.json$~', '~"@playwright/test"\s*:~', 'Playwright', 'testing'],
    ['~package\.json$~', '~"@storybook/~', 'Storybook', 'ui'],
    ['~package\.json$~', '~"socket\.io"\s*:~', 'Socket.IO', 'api'],
    ['~package\.json$~', '~"three"\s*:~', 'three.js', 'ui'],
    ['~package\.json$~', '~"@anthropic-ai/sdk"\s*:~', 'Anthropic SDK', 'ai'],
    ['~package\.json$~', '~"openai"\s*:~', 'OpenAI SDK', 'ai'],
    // PHP
    ['~composer\.json$~', '~"laravel/framework"~', 'Laravel', 'framework'],
    ['~composer\.json$~', '~"symfony/(framework-bundle|http-kernel)"~', 'Symfony', 'framework'],
    ['~composer\.json$~', '~"nette/application"~', 'Nette', 'framework'],
    ['~composer\.json$~', '~"slim/slim"~', 'Slim', 'framework'],
    ['~composer\.json$~', '~"doctrine/orm"~', 'Doctrine ORM', 'data'],
    ['~composer\.json$~', '~"nextras/orm"~', 'Nextras ORM', 'data'],
    ['~composer\.json$~', '~"latte/latte"~', 'Latte', 'ui'],
    ['~composer\.json$~', '~"twig/twig"~', 'Twig', 'ui'],
    ['~composer\.json$~', '~"livewire/livewire"~', 'Livewire', 'ui'],
    ['~composer\.json$~', '~"phpunit/phpunit"~', 'PHPUnit', 'testing'],
    ['~composer\.json$~', '~"nette/tester"~', 'Nette Tester', 'testing'],
    ['~composer\.json$~', '~"pestphp/pest"~', 'Pest', 'testing'],
    ['~composer\.json$~', '~"phpstan/phpstan"~', 'PHPStan', 'build'],
    // Python
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])django([\s"\'=<>~!\],;\[]|$)#mi', 'Django', 'framework'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])flask([\s"\'=<>~!\],;\[]|$)#mi', 'Flask', 'framework'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])fastapi([\s"\'=<>~!\],;\[]|$)#mi', 'FastAPI', 'framework'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])sqlalchemy([\s"\'=<>~!\],;\[]|$)#mi', 'SQLAlchemy', 'data'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])alembic([\s"\'=<>~!\],;\[]|$)#mi', 'Alembic', 'data'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])celery([\s"\'=<>~!\],;\[]|$)#mi', 'Celery', 'infra'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])pydantic([\s"\'=<>~!\],;\[]|$)#mi', 'Pydantic', 'framework'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])pandas([\s"\'=<>~!\],;\[]|$)#mi', 'pandas', 'data'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])numpy([\s"\'=<>~!\],;\[]|$)#mi', 'NumPy', 'data'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])torch([\s"\'=<>~!\],;\[]|$)#mi', 'PyTorch', 'ai'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])tensorflow([\s"\'=<>~!\],;\[]|$)#mi', 'TensorFlow', 'ai'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])scikit-learn([\s"\'=<>~!\],;\[]|$)#mi', 'scikit-learn', 'ai'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])streamlit([\s"\'=<>~!\],;\[]|$)#mi', 'Streamlit', 'ui'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])langchain([\s"\'=<>~!\],;\[-]|$)#mi', 'LangChain', 'ai'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])anthropic([\s"\'=<>~!\],;\[]|$)#mi', 'Anthropic SDK', 'ai'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])openai([\s"\'=<>~!\],;\[]|$)#mi', 'OpenAI SDK', 'ai'],
    ['~(requirements[\w.-]*\.txt|pyproject\.toml|Pipfile|setup\.py|setup\.cfg)$~', '#(^|[\s"\'\[,])pytest([\s"\'=<>~!\],;\[]|$)#mi', 'pytest', 'testing'],
    ['~pyproject\.toml$~', '~\[tool\.poetry\]~', 'Poetry', 'build'],
    ['~(^|/)uv\.lock$~', '~.~', 'uv', 'build'],
    // JVM
    ['~(pom\.xml|build\.gradle(\.kts)?)$~', '~spring-boot~', 'Spring Boot', 'framework'],
    ['~(pom\.xml|build\.gradle(\.kts)?)$~', '~quarkus~', 'Quarkus', 'framework'],
    ['~(pom\.xml|build\.gradle(\.kts)?)$~', '~micronaut~', 'Micronaut', 'framework'],
    ['~(pom\.xml|build\.gradle(\.kts)?)$~', '~io\.ktor~', 'Ktor', 'framework'],
    ['~(pom\.xml|build\.gradle(\.kts)?)$~', '~hibernate~', 'Hibernate', 'data'],
    ['~(pom\.xml|build\.gradle(\.kts)?)$~', '~junit~', 'JUnit', 'testing'],
    ['~(build\.gradle(\.kts)?)$~', '~com\.android\.(application|library)~', 'Android', 'framework'],
    ['~(build\.gradle(\.kts)?)$~', '~androidx\.compose|compose\s*=?\s*true~', 'Jetpack Compose', 'ui'],
    ['~pom\.xml$~', '~.~', 'Maven', 'build'],
    ['~build\.gradle(\.kts)?$~', '~.~', 'Gradle', 'build'],
    // Go
    ['~go\.mod$~', '~gin-gonic/gin~', 'Gin', 'framework'],
    ['~go\.mod$~', '~labstack/echo~', 'Echo', 'framework'],
    ['~go\.mod$~', '~gofiber/fiber~', 'Fiber', 'framework'],
    ['~go\.mod$~', '~go-chi/chi~', 'chi', 'framework'],
    ['~go\.mod$~', '~gorm\.io/gorm~', 'GORM', 'data'],
    ['~go\.mod$~', '~spf13/cobra~', 'Cobra', 'framework'],
    ['~go\.mod$~', '~google\.golang\.org/grpc~', 'gRPC', 'api'],
    // Ruby
    ['~Gemfile$~', '~^\s*gem\s+[\'"]rails[\'"]~m', 'Ruby on Rails', 'framework'],
    ['~Gemfile$~', '~^\s*gem\s+[\'"]sinatra[\'"]~m', 'Sinatra', 'framework'],
    ['~Gemfile$~', '~^\s*gem\s+[\'"]sidekiq[\'"]~m', 'Sidekiq', 'infra'],
    ['~Gemfile$~', '~^\s*gem\s+[\'"]rspec~m', 'RSpec', 'testing'],
    // Rust
    ['~Cargo\.toml$~', '~^\s*tokio\s*=~m', 'Tokio', 'framework'],
    ['~Cargo\.toml$~', '~^\s*actix-web\s*=~m', 'Actix Web', 'framework'],
    ['~Cargo\.toml$~', '~^\s*axum\s*=~m', 'Axum', 'framework'],
    ['~Cargo\.toml$~', '~^\s*rocket\s*=~m', 'Rocket', 'framework'],
    ['~Cargo\.toml$~', '~^\s*(diesel|sqlx|sea-orm)\s*=~m', 'Rust ORM / SQL', 'data'],
    ['~Cargo\.toml$~', '~^\s*tauri\s*=~m', 'Tauri', 'framework'],
    ['~Cargo\.toml$~', '~^\s*bevy\s*=~m', 'Bevy', 'framework'],
    ['~Cargo\.toml$~', '~^\s*serde\s*=~m', 'Serde', 'framework'],
    ['~Cargo\.toml$~', '~^\s*clap\s*=~m', 'clap', 'framework'],
    // .NET
    ['~\.(csproj|fsproj)$~', '~Microsoft\.NET\.Sdk\.Web|Microsoft\.AspNetCore~', 'ASP.NET Core', 'framework'],
    ['~\.(csproj|fsproj)$~', '~Microsoft\.NET\.Sdk\.BlazorWebAssembly|Microsoft\.AspNetCore\.Components~', 'Blazor', 'ui'],
    ['~\.(csproj|fsproj)$~', '~EntityFrameworkCore~', 'Entity Framework Core', 'data'],
    ['~\.(csproj|fsproj)$~', '~<UseMaui>true~', '.NET MAUI', 'ui'],
    ['~\.(csproj|fsproj)$~', '~xunit~i', 'xUnit', 'testing'],
    ['~\.(csproj|fsproj)$~', '~NUnit~', 'NUnit', 'testing'],
    // Dart
    ['~pubspec\.yaml$~', '~^\s*flutter\s*:~m', 'Flutter', 'framework'],
    // Infrastructure
    ['~(^|/)Dockerfile[\w.-]*$~', '~.~', 'Docker', 'infra'],
    ['~(^|/)(docker-)?compose[\w.-]*\.ya?ml$~', '~.~', 'Docker Compose', 'infra'],
    ['~(^|/)(docker-)?compose[\w.-]*\.ya?ml$~', '~image:\s*["\']?(postgres|postgis)~', 'PostgreSQL', 'data'],
    ['~(^|/)(docker-)?compose[\w.-]*\.ya?ml$~', '~image:\s*["\']?(mysql|mariadb)~', 'MySQL / MariaDB', 'data'],
    ['~(^|/)(docker-)?compose[\w.-]*\.ya?ml$~', '~image:\s*["\']?mongo~', 'MongoDB', 'data'],
    ['~(^|/)(docker-)?compose[\w.-]*\.ya?ml$~', '~image:\s*["\']?(redis|valkey)~', 'Redis', 'data'],
    ['~(^|/)(docker-)?compose[\w.-]*\.ya?ml$~', '~image:\s*["\']?rabbitmq~', 'RabbitMQ', 'infra'],
    ['~(^|/)(docker-)?compose[\w.-]*\.ya?ml$~', '~image:\s*["\']?[\w./-]*kafka~', 'Kafka', 'infra'],
    ['~(^|/)(docker-)?compose[\w.-]*\.ya?ml$~', '~image:\s*["\']?[\w./-]*(elasticsearch|opensearch)~', 'Elasticsearch', 'data'],
    ['~(^|/)(docker-)?compose[\w.-]*\.ya?ml$~', '~image:\s*["\']?nginx~', 'nginx', 'infra'],
    ['~^\.github/workflows/[^/]+\.ya?ml$~', '~.~', 'GitHub Actions', 'infra'],
    ['~^\.gitlab-ci\.yml$~', '~.~', 'GitLab CI', 'infra'],
    ['~(^|/)Jenkinsfile$~', '~.~', 'Jenkins', 'infra'],
    ['~\.tf$~', '~.~', 'Terraform', 'infra'],
    ['~(^|/)Chart\.yaml$~', '~.~', 'Helm', 'infra'],
    ['~(^|/)(k8s|kubernetes|manifests)/[^/]+\.ya?ml$~', '~kind:\s*(Deployment|Service)~', 'Kubernetes', 'infra'],
    ['~(^|/)serverless\.ya?ml$~', '~.~', 'Serverless Framework', 'infra'],
    ['~(^|/)vercel\.json$~', '~.~', 'Vercel', 'infra'],
    ['~(^|/)netlify\.toml$~', '~.~', 'Netlify', 'infra'],
    ['~(^|/)(schema\.prisma)$~', '~.~', 'Prisma', 'data'],
    ['~(^|/)CMakeLists\.txt$~', '~.~', 'CMake', 'build'],
    ['~(^|/)Makefile$~', '~.~', 'Make', 'build'],
    ['~(^|/)(pnpm-workspace\.yaml|lerna\.json|nx\.json)$~', '~.~', 'Monorepo', 'build'],
];

/** @return list<array{name:string, cat:string}> */
function tech_detect(string $root, array $paths): array {
    $found = [];
    $checked = 0;
    $cache = [];
    foreach ($paths as $p) {
        if (substr_count($p, '/') > 4 && !str_starts_with($p, '.github/')) continue;
        foreach (TECH_RULES as [$fileRe, $needle, $name, $cat]) {
            if (isset($found[$name]) || !preg_match($fileRe, $p)) continue;
            if ($needle !== '~.~') {
                if (!array_key_exists($p, $cache)) {
                    if (++$checked > 400) continue;
                    $cache[$p] = (string)@file_get_contents($root . '/' . $p, false, null, 0, 400_000);
                }
                if (!preg_match($needle, $cache[$p])) continue;
            }
            $found[$name] = ['name' => $name, 'cat' => $cat];
        }
    }
    $order = ['language' => 0, 'framework' => 1, 'ui' => 2, 'api' => 3, 'data' => 4, 'ai' => 5, 'infra' => 6, 'build' => 7, 'testing' => 8];
    $list = array_values($found);
    usort($list, fn($a, $b) => ($order[$a['cat']] ?? 9) <=> ($order[$b['cat']] ?? 9) ?: strcmp($a['name'], $b['name']));
    return $list;
}
