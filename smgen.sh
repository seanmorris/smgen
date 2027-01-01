#!/usr/bin/env bash

set -euo pipefail

SOURCE_PATH=${BASH_SOURCE[0]}
while [ -h "${SOURCE_PATH}" ]; do
	SOURCE_DIR=$( cd -P -- "$( dirname -- "${SOURCE_PATH}" )" >/dev/null 2>&1 && pwd )
	SOURCE_PATH=$(readlink "${SOURCE_PATH}")
	[[ ${SOURCE_PATH} != /* ]] && SOURCE_PATH="${SOURCE_DIR}/${SOURCE_PATH}"
done
SCRIPT_DIR=$( cd -P -- "$( dirname -- "${SOURCE_PATH}" )" >/dev/null 2>&1 && pwd )
SMGEN_CORE_STATIC_DIR="${SCRIPT_DIR}/static"
PROJECT_DIR=$(pwd -P)

SCALAR_CONFIG_KEYS=(
	BASE_URL OUTPUT_DIR PAGES_DIR TEMPLATE_DIR STATIC_DIR HELPERS_DIR
	DEFAULT_THEME PRODUCT_NAME ORGANIZATION TAGLINE TITLE_PREFIX HIGHLIGHT_STYLE
	HEADER FOOTER DEV_PORT INHERIT_CORE_STATIC SEARCH_ENABLED SEARCH_READER
	PHP PANDOC YQ SMG_SEARCH ASPELL ASPELL_DICT SMGEN_ENVIRONMENT environment SMGEN_ENGINE BUILD_JOBS
)
LIST_CONFIG_KEYS=(
	STYLES INLINE_STYLES SCRIPTS DEFER_SCRIPTS INLINE_SCRIPTS
	BODY_SCRIPTS INLINE_BODY_SCRIPTS CORE_ASSETS NAVIGATION_WIDGETS PLUGINS
)
STRUCTURED_CONFIG_KEYS=(MENUS MENU_REGIONS RSS_FEEDS LLMS OPENGRAPH)
CONFIG_KEYS=("${SCALAR_CONFIG_KEYS[@]}" "${LIST_CONFIG_KEYS[@]}" "${STRUCTURED_CONFIG_KEYS[@]}")

declare -A CALLER_CONFIG_SET=()
declare -A CALLER_CONFIG_VALUE=()
for CONFIG_KEY in "${CONFIG_KEYS[@]}"; do
	if declare -p "${CONFIG_KEY}" >/dev/null 2>&1; then
		CALLER_CONFIG_SET["${CONFIG_KEY}"]=1
		CALLER_CONFIG_VALUE["${CONFIG_KEY}"]=${!CONFIG_KEY}
	fi
done

list_has_value()
{
	local values=$1
	local expected=$2
	local value

	while IFS= read -r value; do
		[ "${value}" != "${expected}" ] || return 0
	done <<< "${values}"
	return 1
}

configure_navigation_assets()
{
	local navigation_file=${1:-}
	local asset

	[ -n "${navigation_file}" ] && [ -f "${navigation_file}" ] || return 0
	while IFS= read -r asset; do
		[ -n "${asset}" ] || continue
		list_has_value "${STYLES}" "${asset}" && continue
		if [ -n "${STYLES}" ]; then
			STYLES+=$'\n'
		fi
		STYLES+="${asset}"
	done < <("${PHP}" -r '
		$data = json_decode(file_get_contents($argv[1]), true);
		foreach($data["assets"] ?? [] as $asset) echo $asset, "\n";
	' "${navigation_file}")
}

load_config()
{
	local selected_environment bootstrap_php records action name value had_allexport=0
	if [ "${CALLER_CONFIG_SET[SMGEN_ENVIRONMENT]:-}" = "1" ]; then
		selected_environment=${CALLER_CONFIG_VALUE[SMGEN_ENVIRONMENT]}
	elif [ "${CALLER_CONFIG_SET[environment]:-}" = "1" ]; then
		selected_environment=${CALLER_CONFIG_VALUE[environment]}
	else
		selected_environment=""
	fi
	bootstrap_php=${CALLER_CONFIG_VALUE[PHP]:-php}
	require_command "${bootstrap_php}" "php"
	records=$(mktemp "${TMPDIR:-/tmp}/smgen-config.XXXXXX")
	trap 'rm -f -- "${records}"' RETURN
	"${bootstrap_php}" "${SCRIPT_DIR}/bin/smgen.php" config-export "${selected_environment}" "${CALLER_CONFIG_VALUE[SMGEN_ENGINE]:-}" > "${records}"
	while IFS= read -r -d '' action && IFS= read -r -d '' name && IFS= read -r -d '' value; do
		case "${action}" in
			set) printf -v "${name}" '%s' "${value}" ;;
			unset) unset "${name}" ;;
			*) echo "Invalid configuration record from PHP engine." >&2; exit 1 ;;
		esac
	done < "${records}"
	export SMGEN_CONFIG_SNAPSHOT
	# An assignment under allexport marks a real shell override, even when its
	# text matches the YAML mirror. This also distinguishes empty strings/nulls.
	case $- in *a*) had_allexport=1 ;; esac
	for CONFIG_KEY in "${CONFIG_KEYS[@]}"; do
		export -n "${CONFIG_KEY?}"
	done
	set -a

	if [ -f .smgen-rc ]; then
		# shellcheck source=/dev/null
		. ./.smgen-rc
	fi

	if [ -f .env ]; then
		# shellcheck source=/dev/null
		. ./.env
	fi
	[ "${had_allexport}" = "1" ] || set +a

	SMGEN_CONFIG_OVERRIDES=""
	for CONFIG_KEY in "${CONFIG_KEYS[@]}"; do
		if [[ $(declare -p "${CONFIG_KEY}" 2>/dev/null) =~ ^declare\ -[^[:space:]]*x ]]; then
			SMGEN_CONFIG_OVERRIDES+="${CONFIG_KEY} "
		fi
		if [ "${CALLER_CONFIG_SET[${CONFIG_KEY}]:-}" = "1" ]; then
			printf -v "${CONFIG_KEY}" '%s' "${CALLER_CONFIG_VALUE[${CONFIG_KEY}]}"
			SMGEN_CONFIG_OVERRIDES+="${CONFIG_KEY} "
		fi
	done

	for CONFIG_KEY in "${CONFIG_KEYS[@]}"; do
		if declare -p "${CONFIG_KEY}" >/dev/null 2>&1; then
			export "${CONFIG_KEY}=${!CONFIG_KEY}"
		else
			unset "${CONFIG_KEY}"
		fi
	done

	SMGEN_ENVIRONMENT=${SMGEN_ENVIRONMENT:-${environment:-}}
	export SMGEN_ENVIRONMENT SMGEN_CONFIG_OVERRIDES
	"${bootstrap_php}" "${SCRIPT_DIR}/bin/smgen.php" config-resolve > "${records}"
	while IFS= read -r -d '' action && IFS= read -r -d '' name && IFS= read -r -d '' value; do
		case "${action}" in
			set) export "${name}=${value}" ;;
			unset) unset "${name}" ;;
			*) echo "Invalid configuration record from PHP engine." >&2; exit 1 ;;
		esac
	done < "${records}"
	rm -f -- "${records}"
	trap - RETURN
}

require_command()
{
	local command_name=$1
	local description=${2:-${command_name}}
	if ! command -v "${command_name}" >/dev/null 2>&1; then
		echo "${description} is required." >&2
		exit 1
	fi
}

canonical_existing_path()
{
	# The PHP source is intentionally single-quoted shell text.
	# shellcheck disable=SC2016
	"${PHP}" -r '
		$path = realpath($argv[1]);
		if($path === false) exit(1);
		echo $path;
	' "${1}"
}

resolve_project_helper_path()
{
	local helper_name=$1
	local project_candidate="${HELPERS_DIR}/${helper_name}"

	if [ -f "${project_candidate}" ]; then
		printf '%s\n' "${project_candidate}"
		return 0
	fi

	printf '%s\n' "${SCRIPT_DIR}/helpers/${helper_name}"
}

resolve_asset_url()
{
	local path=$1
	local base=${BASE_URL%/}
	case "${path}" in
		http://*|https://*|//*|data:*|mailto:*|tel:*) printf '%s\n' "${path}" ;;
		*)
			if [ -n "${base}" ]; then
				printf '%s/%s\n' "${base}" "${path#/}"
			else
				printf '/%s\n' "${path#/}"
			fi
			;;
	esac
}

public_output_path()
{
	local path=${1//\\//}
	path=${path#/}
	if [ "${path}" = "index.html" ]; then
		printf '/\n'
	elif [[ ${path} == */index.html ]]; then
		printf '/%s\n' "${path%index.html}"
	else
		printf '/%s\n' "${path}"
	fi
}

resolve_template_path()
{
	local candidate=$1
	local template_root resolved

	template_root=$(canonical_existing_path "${TEMPLATE_DIR}") || return 1
	resolved=$(canonical_existing_path "${candidate}") || return 1

	case "${resolved}" in
		"${template_root}"|"${template_root}/"*) printf '%s\n' "${resolved}" ;;
		*) return 1 ;;
	esac
}

copy_static_tree()
{
	local source_dir=$1
	local destination_dir=$2
	local entries=()

	[ -d "${source_dir}" ] || return 0
	shopt -s dotglob nullglob
	entries=("${source_dir}"/*)
	shopt -u dotglob nullglob
	[ "${#entries[@]}" -gt 0 ] || return 0
	cp -Rp "${entries[@]}" "${destination_dir}/"
}

copy_selected_static_assets()
{
	local source_dir=$1
	local destination_dir=$2
	local assets=$3
	local asset relative source_path resolved_source source_root dest_path

	[ -n "${assets}" ] || return 0
	source_root=$(canonical_existing_path "${source_dir}")

	while IFS= read -r asset; do
		[ -n "${asset}" ] || continue
		relative=${asset#/}
		if [ -z "${relative}" ] || [[ /${relative}/ == *"/../"* ]]; then
			echo "Invalid core asset path: ${asset}" >&2
			return 1
		fi

		source_path="${source_dir}/${relative}"
		resolved_source=$(canonical_existing_path "${source_path}") || {
			echo "Core asset not found: ${asset}" >&2
			return 1
		}
		case "${resolved_source}" in
			"${source_root}/"*) ;;
			*) echo "Core asset must stay inside ${source_dir}: ${asset}" >&2; return 1 ;;
		esac

		dest_path="${destination_dir}/${relative}"
		mkdir -p "$(dirname "${dest_path}")"
		cp -Rp "${resolved_source}" "${dest_path}"
	done <<< "${assets}"
}

frontmatter_value()
{
	local file=$1
	local expression=$2
	local first_line

	IFS= read -r first_line < "${file}" || true
	first_line=${first_line%$'\r'}
	if [ "${first_line}" != "---" ]; then
		printf '%s\n' ""
		return 0
	fi

	"${YQ}" --front-matter=extract -r "${expression}" "${file}"
}

validate_page_argument()
{
	local requested=$1
	local pages_root requested_path

	[ -e "${requested}" ] || {
		echo "Page path does not exist: ${requested}" >&2
		return 1
	}
	pages_root=$(canonical_existing_path "${PAGES_DIR}")
	requested_path=$(canonical_existing_path "${requested}")
	case "${requested_path}" in
		"${pages_root}"|"${pages_root}/"*) ;;
		*) echo "Page path must stay inside ${PAGES_DIR}: ${requested}" >&2; return 1 ;;
	esac
}

validate_output_path()
{
	local output_parent output_name project_root protected protected_path

	if [ -L "${OUTPUT_DIR}" ]; then
		echo "OUTPUT_DIR must not be a symbolic link: ${OUTPUT_DIR}" >&2
		return 1
	fi

	output_parent=$(dirname "${OUTPUT_DIR}")
	output_name=$(basename "${OUTPUT_DIR}")
	if [ -z "${output_name}" ] || [ "${output_name}" = "." ] || [ "${output_name}" = ".." ] || [ "${output_name}" = "/" ]; then
		echo "Unsafe OUTPUT_DIR: ${OUTPUT_DIR}" >&2
		return 1
	fi
	mkdir -p "${output_parent}"
	output_parent=$(canonical_existing_path "${output_parent}")
	OUTPUT_ABS="${output_parent}/${output_name}"
	project_root=$(canonical_existing_path "${PROJECT_DIR}")

	if [ "${OUTPUT_ABS}" = "/" ] || [ "${OUTPUT_ABS}" = "${project_root}" ]; then
		echo "OUTPUT_DIR must not be the filesystem or project root." >&2
		return 1
	fi

	for protected in "${PAGES_DIR}" "${TEMPLATE_DIR}" "${STATIC_DIR}" "${HELPERS_DIR}"; do
		[ -e "${protected}" ] || continue
		protected_path=$(canonical_existing_path "${protected}")
		case "${OUTPUT_ABS}" in
			"${protected_path}"|"${protected_path}/"*)
				echo "OUTPUT_DIR must not overlap a source directory: ${protected}" >&2
				return 1
				;;
		esac
		case "${protected_path}" in
			"${OUTPUT_ABS}/"*)
				echo "OUTPUT_DIR must not contain a source directory: ${protected}" >&2
				return 1
				;;
		esac
	done
}

resolve_search_setting()
{
	case "${SEARCH_ENABLED}" in
		1|true|yes) SEARCH_ENABLED=1 ;;
		0|false|no) SEARCH_ENABLED=0 ;;
		auto)
			if command -v "${SMG_SEARCH}" >/dev/null 2>&1 || [ -f "${STATIC_DIR}/search.bin" ]; then
				SEARCH_ENABLED=1
			else
				SEARCH_ENABLED=0
			fi
			;;
		*) echo "SEARCH_ENABLED must be auto, 1, or 0." >&2; return 1 ;;
	esac
	export SEARCH_ENABLED
}

prepare_search_reader()
{
	local destination_dir=$1
	local relative reader_path

	[ "${SEARCH_ENABLED}" = "1" ] || return 0
	case "${SEARCH_READER}" in
		http://*|https://*|//*) return 0 ;;
	esac

	relative=${SEARCH_READER#/}
	if [ -z "${relative}" ] || [[ /${relative}/ == *"/../"* ]]; then
		echo "Invalid SEARCH_READER path: ${SEARCH_READER}" >&2
		return 1
	fi
	reader_path="${destination_dir}/${relative}"
	if [ ! -f "${reader_path}" ] && [ "${relative}" = "vendor/smgen-search/SearchReader.mjs" ]; then
		mkdir -p "${destination_dir}/vendor/smgen-search"
		copy_static_tree "${SMGEN_CORE_STATIC_DIR}/vendor/smgen-search" "${destination_dir}/vendor/smgen-search"
	fi
	if [ ! -f "${reader_path}" ]; then
		echo "Search reader not found in static output: ${SEARCH_READER}" >&2
		return 1
	fi
}

resolve_build_jobs()
{
	local value=${BUILD_JOBS:-auto} detected
	case "${value}" in
		''|auto|AUTO|Auto)
			detected=$(nproc 2>/dev/null || getconf _NPROCESSORS_ONLN 2>/dev/null || true)
			[[ ${detected} =~ ^[1-9][0-9]*$ ]] && printf '%s\n' "${detected}" || printf '4\n'
			;;
		*)
			if [[ ! ${value} =~ ^[1-9][0-9]*$ ]]; then
				echo "BUILD_JOBS must be \"auto\" or a positive integer: ${value}" >&2
				return 1
			fi
			printf '%s\n' "${value}"
			;;
	esac
}

build_site_bash()
{
	local requested_path=${1:-}
	local output_parent output_name backup_path="" page_file relative_path
	local directory base extension page_name destination template toc_value
	local template_file style pages_root css_urls defaults_file
	local build_jobs pandoc_status failed_pages index
	local BUILD_DIR="" WORK_DIR="" NAV_DATA_FILE="" PAGE_MANIFEST="" OUTPUT_ABS=""
	local -a php_args defaults_files=() page_targets=() page_sources=() page_destinations=()
	local -A output_destinations=()

	require_command "${PHP}" "php"
	require_command "${YQ}" "yq"
	require_command "${PANDOC}" "pandoc"
	require_command xargs
	if ! "${PHP}" -r 'exit(extension_loaded("yaml") ? 0 : 1);'; then
		echo "The PHP YAML extension is required." >&2
		return 1
	fi

	[ -d "${PAGES_DIR}" ] || { echo "PAGES_DIR does not exist: ${PAGES_DIR}" >&2; return 1; }
	[ -d "${TEMPLATE_DIR}" ] || { echo "TEMPLATE_DIR does not exist: ${TEMPLATE_DIR}" >&2; return 1; }
	[ -z "${requested_path}" ] || validate_page_argument "${requested_path}"
	validate_output_path
	resolve_search_setting
	pages_root=$(canonical_existing_path "${PAGES_DIR}")

	if [ -f ./before-smgen.sh ]; then
		bash ./before-smgen.sh
	fi

	output_parent=$(dirname "${OUTPUT_ABS}")
	output_name=$(basename "${OUTPUT_ABS}")
	SMGEN_CLEANUP_BUILD_DIR=""
	SMGEN_CLEANUP_WORK_DIR=""
	SMGEN_CLEANUP_OUTPUT_ABS=${OUTPUT_ABS}
	SMGEN_CLEANUP_BACKUP_PATH=""
	SMGEN_CLEANUP_OUTPUT_INSTALLED=0
	SMGEN_CLEANUP_BUILD_COMMITTED=0
	cleanup_build()
	{
		if [ "${SMGEN_CLEANUP_OUTPUT_INSTALLED:-0}" = "1" ] && [ "${SMGEN_CLEANUP_BUILD_COMMITTED:-0}" != "1" ]; then
			rm -rf -- "${SMGEN_CLEANUP_OUTPUT_ABS}"
			[ -z "${SMGEN_CLEANUP_BACKUP_PATH:-}" ] || [ ! -e "${SMGEN_CLEANUP_BACKUP_PATH}" ] || mv "${SMGEN_CLEANUP_BACKUP_PATH}" "${SMGEN_CLEANUP_OUTPUT_ABS}"
		fi
		[ -z "${SMGEN_CLEANUP_BUILD_DIR:-}" ] || rm -rf -- "${SMGEN_CLEANUP_BUILD_DIR}"
		[ -z "${SMGEN_CLEANUP_WORK_DIR:-}" ] || rm -rf -- "${SMGEN_CLEANUP_WORK_DIR}"
		SMGEN_CLEANUP_BUILD_DIR=""
		SMGEN_CLEANUP_WORK_DIR=""
		SMGEN_CLEANUP_BACKUP_PATH=""
		trap - RETURN EXIT
	}
	trap cleanup_build RETURN EXIT
	BUILD_DIR=$(mktemp -d "${output_parent}/.${output_name}.smgen-build.XXXXXX")
	SMGEN_CLEANUP_BUILD_DIR=${BUILD_DIR}
	chmod 0755 "${BUILD_DIR}"
	WORK_DIR=$(mktemp -d "${TMPDIR:-/tmp}/smgen.XXXXXX")
	SMGEN_CLEANUP_WORK_DIR=${WORK_DIR}

	if [ -n "${CORE_ASSETS}" ]; then
		copy_selected_static_assets "${SMGEN_CORE_STATIC_DIR}" "${BUILD_DIR}" "${CORE_ASSETS}"
	elif [ "${INHERIT_CORE_STATIC}" = "1" ]; then
		copy_static_tree "${SMGEN_CORE_STATIC_DIR}" "${BUILD_DIR}"
	fi
	copy_static_tree "${STATIC_DIR}" "${BUILD_DIR}"

	NAV_DATA_FILE="${WORK_DIR}/navigation.json"
	PAGE_MANIFEST="${WORK_DIR}/pages.tsv"
	: > "${PAGE_MANIFEST}"
	"${PHP}" "$(resolve_project_helper_path navigation-data.php)" "${PAGES_DIR}" > "${NAV_DATA_FILE}"
	export SMGEN_NAV_DATA="${NAV_DATA_FILE}"
	configure_navigation_assets "${NAV_DATA_FILE}"
	export STYLES
	prepare_search_reader "${BUILD_DIR}"

	php_args=(
		-d display_errors=stderr
		-d "auto_prepend_file=${SCRIPT_DIR}/helpers/bootstrap.php"
		-d "include_path=${SCRIPT_DIR}/helpers"
	)

	echo -e "\e[33;4mBuilding pages...\e[0m"
	while IFS= read -r -d $'\0' page_file; do
		relative_path=${page_file#"${pages_root}"/}
		[ "${relative_path}" != ".fm.yaml" ] || continue
		[[ ${relative_path} != */.fm.yaml ]] || continue

		directory=$(dirname "${relative_path}")
		base=$(basename "${relative_path}")
		extension=${base##*.}
		page_name=${base%.*}
		if [ "${directory}" = "." ]; then
			destination="${page_name}.html"
		else
			destination="${directory}/${page_name}.html"
		fi
		if [[ ${destination} == *$'\n'* || ${destination} == *$'\t'* ]]; then
			echo "Page paths must not contain tabs or newlines: ${relative_path}" >&2
			return 1
		fi
		if [ "${output_destinations[${destination}]+set}" = "set" ]; then
			echo "Multiple pages map to the same output: ${destination}" >&2
			return 1
		fi
		output_destinations["${destination}"]=${page_file}
		mkdir -p "${BUILD_DIR}/$(dirname "${destination}")"
		echo -e "\e[37m  ${page_file}...\e[0m"

		template=$(frontmatter_value "${page_file}" '.template // ""')
		if [ -n "${template}" ] && [ "${template}" != "null" ]; then
			template=$(resolve_template_path "${template}") || {
				echo "Template must be inside ${TEMPLATE_DIR}: ${template}" >&2
				return 1
			}
		else
			template="${TEMPLATE_DIR}/page.php"
			[ ! -f "${TEMPLATE_DIR}/${extension}-page.php" ] || template="${TEMPLATE_DIR}/${extension}-page.php"
			[ ! -f "${TEMPLATE_DIR}/${extension}-template.html" ] || template="${TEMPLATE_DIR}/${extension}-template.html"
		fi
		template=$(resolve_template_path "${template}") || {
			echo "Template must be inside ${TEMPLATE_DIR}: ${template}" >&2
			return 1
		}

		toc_value=$(frontmatter_value "${page_file}" '.TOC')
		if [ -z "${toc_value}" ] || [ "${toc_value}" = "null" ]; then
			toc_value=$(frontmatter_value "${page_file}" '.toc')
		fi
		if [ -z "${toc_value}" ] || [ "${toc_value}" = "null" ]; then
			toc_value=true
		fi
		template_file=$(mktemp "${WORK_DIR}/template.XXXXXX")

		CURRENT_PAGE="$(public_output_path "${destination}")" \
		SMGEN_PAGE_FILE="${page_file}" \
		SMGEN_BUILD_DIR="${BUILD_DIR}" \
		SMGEN_CORE_DIR="${SCRIPT_DIR}" \
		SMGEN_PROJECT_DIR="${PROJECT_DIR}" \
		SMGEN_PROJECT_HELPERS_DIR="${HELPERS_DIR}" \
		"${PHP}" "${php_args[@]}" "${template}" "${page_file}" > "${template_file}"

		css_urls=""
		while IFS= read -r style; do
			[ -n "${style}" ] && css_urls+="$(resolve_asset_url "${style}")"$'\n'
		done <<< "${STYLES}"
		defaults_file=$(mktemp "${WORK_DIR}/pandoc.XXXXXX")
		SMGEN_PANDOC_CSS="${css_urls}" SMGEN_PANDOC_HEADERS="${INLINE_STYLES}" "${PHP}" -r '
			$lines = static fn(string $value): array => array_values(array_filter(explode("\n", $value), static fn(string $line): bool => $line !== ""));
			$defaults = ["from" => "markdown", "to" => "html", "standalone" => true, "toc" => $argv[1] !== "false"];
			if($argv[2] !== "") $defaults["highlight-style"] = $argv[2];
			if($argv[3] !== "") $defaults["title-prefix"] = $argv[3];
			$defaults["filters"] = [$argv[4]];
			$defaults["template"] = $argv[5];
			$defaults["include-in-header"] = $lines((string) getenv("SMGEN_PANDOC_HEADERS"));
			$defaults["css"] = $lines((string) getenv("SMGEN_PANDOC_CSS"));
			$defaults["output-file"] = $argv[6];
			$defaults["input-files"] = [$argv[7]];
			echo json_encode($defaults, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		' -- "${toc_value}" "${HIGHLIGHT_STYLE}" "${TITLE_PREFIX}" "$(resolve_project_helper_path domain.lua)" \
			"${template_file}" "${BUILD_DIR}/${destination}" "${page_file}" > "${defaults_file}"
		defaults_files+=("${defaults_file}")
		page_targets+=("${BUILD_DIR}/${destination}")
		page_sources+=("${page_file}")
		page_destinations+=("${destination}")
	done < <(find "${pages_root}" -type f -print0)

	if [ "${#defaults_files[@]}" -gt 0 ]; then
		build_jobs=$(resolve_build_jobs) || return 1
		echo -e "\e[37m  Converting ${#defaults_files[@]} page(s) with ${build_jobs} Pandoc job(s)...\e[0m"
		pandoc_status=0
		printf '%s\0' "${defaults_files[@]}" | BASE_URL="${BASE_URL}" xargs -0 -P "${build_jobs}" -n 1 "${PANDOC}" --data-dir=. -d || pandoc_status=$?
		failed_pages=""
		for index in "${!page_targets[@]}"; do
			[ -f "${page_targets[${index}]}" ] || failed_pages+="${failed_pages:+, }${page_sources[${index}]}"
		done
		if [ -n "${failed_pages}" ]; then
			echo "Pandoc failed for page(s): ${failed_pages}" >&2
			return 1
		fi
		if [ "${pandoc_status}" -ne 0 ]; then
			echo "Pandoc conversion failed with status ${pandoc_status}." >&2
			return 1
		fi
		for index in "${!page_destinations[@]}"; do
			printf '%s\t%s\n' "${page_destinations[${index}]}" "${page_sources[${index}]}" >> "${PAGE_MANIFEST}"
		done
	fi

	if [ "${SEARCH_ENABLED}" = "1" ] && command -v "${SMG_SEARCH}" >/dev/null 2>&1; then
		echo -e "\e[33;4mAssembling search index...\e[0m"
		"${SMG_SEARCH}" build-index "${PAGES_DIR}" "${BUILD_DIR}/search.bin"
	elif [ "${SEARCH_ENABLED}" = "1" ] && [ ! -f "${BUILD_DIR}/search.bin" ]; then
		echo "Search is enabled, but no search index or smgen-search executable is available." >&2
		return 1
	fi

	echo -e "\e[33;4mAssembling sitemap...\e[0m"
	"${PHP}" "${php_args[@]}" "$(resolve_project_helper_path sitemap.php)" "${BASE_URL}" "${BUILD_DIR}" "${PAGE_MANIFEST}" > "${BUILD_DIR}/sitemap.xml"
	"${PHP}" "${php_args[@]}" "$(resolve_project_helper_path llms.php)" "${BASE_URL}" "${BUILD_DIR}" "${PAGE_MANIFEST}" "${PAGES_DIR}"
	"${PHP}" "${php_args[@]}" "$(resolve_project_helper_path rss.php)" "${BASE_URL}" "${BUILD_DIR}" "${PAGE_MANIFEST}"

	if [ -e "${OUTPUT_ABS}" ]; then
		backup_path=$(mktemp -d "${output_parent}/.${output_name}.smgen-backup.XXXXXX")
		SMGEN_CLEANUP_BACKUP_PATH=${backup_path}
		rmdir "${backup_path}"
		mv "${OUTPUT_ABS}" "${backup_path}"
	fi

	if ! mv "${BUILD_DIR}" "${OUTPUT_ABS}"; then
		[ -z "${backup_path}" ] || mv "${backup_path}" "${OUTPUT_ABS}"
		return 1
	fi
	BUILD_DIR=""
	SMGEN_CLEANUP_BUILD_DIR=""
	SMGEN_CLEANUP_OUTPUT_INSTALLED=1

	if [ -f ./after-smgen.sh ] && ! bash ./after-smgen.sh; then
		echo "after-smgen.sh failed; restored the previous output." >&2
		return 1
	fi

	SMGEN_CLEANUP_BUILD_COMMITTED=1
	[ -z "${backup_path}" ] || rm -rf -- "${backup_path}"
	SMGEN_CLEANUP_BACKUP_PATH=""
	rm -rf -- "${WORK_DIR}"
	WORK_DIR=""
	SMGEN_CLEANUP_WORK_DIR=""
	trap - RETURN EXIT
}

build_site()
{
	case "${SMGEN_ENGINE}" in
		php) "${PHP}" "${SCRIPT_DIR}/bin/smgen.php" build "${1:-}" ;;
		bash) build_site_bash "${1:-}" ;;
		*) echo "SMGEN_ENGINE must be php or bash." >&2; return 1 ;;
	esac
}

watch_site()
{
	local server_pid filepath event candidate
	local -a watch_paths

	require_command "${PHP}" "php"
	require_command inotifywait "inotifywait (inotify-tools)"
	build_site

	echo "Serving on http://localhost:${DEV_PORT}; press ctrl+c to exit."
	"${PHP}" -S "0.0.0.0:${DEV_PORT}" -t "${OUTPUT_DIR}" &
	server_pid=$!
	trap 'kill "${server_pid}" 2>/dev/null || true' EXIT
	trap 'exit 130' INT
	trap 'exit 143' TERM

	for candidate in "${PAGES_DIR}" "${STATIC_DIR}" "${TEMPLATE_DIR}" "${HELPERS_DIR}" \
		"${PROJECT_DIR}/.smgen.yaml" "${PROJECT_DIR}/.smgen-rc" "${PROJECT_DIR}/.env" \
		"${PROJECT_DIR}/before-smgen.sh" "${PROJECT_DIR}/after-smgen.sh"; do
		[ -e "${candidate}" ] || continue
		watch_paths+=("$(canonical_existing_path "${candidate}")")
	done
	if [ "${SMGEN_ENGINE}" = "php" ]; then
		while IFS= read -r -d '' candidate; do
			watch_paths+=("${candidate}")
		done < <("${PHP}" "${SCRIPT_DIR}/bin/smgen.php" watch-paths)
	fi
	inotifywait -m -r -e close_write,create,delete,move --exclude '(^|/)\.smgen-generated(/|$)' --format '%w%f|%e' "${watch_paths[@]}" 2>/dev/null |
	while IFS='|' read -r filepath event; do
		echo "Change detected: ${filepath} (${event})"
		if ! "${BASH_SOURCE[0]}" build; then
			echo "Rebuild failed; continuing to serve the last successful output." >&2
		fi
	done

	wait "${server_pid}"
}

COMMAND=${1:-help}
case "${COMMAND}" in
	help|-h|--help)
		echo "Usage: $(basename "$0") <command>"
		echo
		echo "Commands:"
		echo "  init [--reusable-templates]"
		echo "                      Initialize a new site in current directory"
		echo "  build [path]        Build the complete site atomically"
		echo "  watch               Build, serve, and rebuild on filesystem changes"
		echo "  serve               Serve the generated output locally"
		echo "  proofread [path]    Proofread one or all documents"
		echo "  create-random-page  Create a random lorem Markdown page"
		echo "  help                Show this help message"
		;;

	init|i)
		load_config
		if [ -n "$(ls -A ./)" ]; then
			echo "Directory is not empty." >&2
			exit 1
		fi
		require_command curl
		mkdir -p "${OUTPUT_DIR}" pages static templates
		cp "${SCRIPT_DIR}/.smgen-rc-default" ./.smgen-rc
		if [ "${2:-}" = "--reusable-templates" ]; then
			cp "${SCRIPT_DIR}/templates/reusable/page.smgen.php" templates/page.smgen.php
			cp "${SCRIPT_DIR}/templates/reusable/header.smgen.php" templates/header.smgen.php
			cp "${SCRIPT_DIR}/templates/reusable/footer.smgen.php" templates/footer.smgen.php
			cat >> ./.smgen-rc <<'EOF'

HEADER=templates/header.smgen.php
FOOTER=templates/footer.smgen.php
EOF
		elif [ -n "${2:-}" ]; then
			echo "Unknown init option: ${2}" >&2
			exit 1
		else
			cp "${SCRIPT_DIR}/templates/page.php" "${SCRIPT_DIR}/templates/header.php" "${SCRIPT_DIR}/templates/footer.php" templates/
		fi
		cp "${SCRIPT_DIR}/static/default.css" "${SCRIPT_DIR}/static/scrollbar.css" "${SCRIPT_DIR}/static/main.js" "${SCRIPT_DIR}/static/search.js" static/
		cp "${SCRIPT_DIR}/static/search.svg" "${SCRIPT_DIR}/static/github.svg" "${SCRIPT_DIR}/static/logo.svg" static/
		cp "${SCRIPT_DIR}/static/sun.svg" "${SCRIPT_DIR}/static/moon.svg" static/
		cp "${SCRIPT_DIR}/static/icon-16.png" "${SCRIPT_DIR}/static/sitemap-badge.png" static/
		mkdir -p static/vendor
		cp -Rp "${SCRIPT_DIR}/static/vendor/smgen-search" static/vendor/
		curl -fsSL "https://jaspervdj.be/lorem-markdownum/markdown.txt?p=5" -o ./pages/index.md
		;;

	build|b)
		load_config
		build_site "${2:-}"
		;;

	watch|w)
		load_config
		watch_site
		;;

	serve|s)
		load_config
		require_command "${PHP}" "php"
		[ -d "${OUTPUT_DIR}" ] || { echo "OUTPUT_DIR does not exist; run smgen build first." >&2; exit 1; }
		echo "Serving on http://localhost:${DEV_PORT}; press ctrl+c to exit."
		"${PHP}" -S "localhost:${DEV_PORT}" -t "${OUTPUT_DIR}"
		;;

	proofread|pr)
		load_config
		require_command "${ASPELL}" "aspell"
		ASPELL_FLAGS=(-t --home-dir=./ --personal="${ASPELL_DICT}")
		if [ "$#" -gt 1 ]; then
			"${ASPELL}" "${ASPELL_FLAGS[@]}" list < "${2}" | sort -u
		else
			CURRENT_CODE=0
			while IFS= read -r -d $'\0' FILE; do
				if "${ASPELL}" "${ASPELL_FLAGS[@]}" list < "${FILE}" | grep -q .; then
					CURRENT_CODE=1
					echo "${FILE} needs proofreading."
				fi
			done < <(find "${PAGES_DIR}" -type f -name '*.md' -print0)
			exit "${CURRENT_CODE}"
		fi
		;;

	create-random-page)
		load_config
		require_command curl
		[ -r /usr/share/dict/words ] || { echo "/usr/share/dict/words is required." >&2; exit 1; }
		PAGE_WORD=$(awk 'BEGIN { srand() } NF { n++; if(rand() < 1/n) word=$0 } END { print word }' /usr/share/dict/words | tr -cd '[:alnum:]_-')
		[ -n "${PAGE_WORD}" ] || { echo "Unable to choose a word from /usr/share/dict/words." >&2; exit 1; }
		PAGE_FILE="${PAGES_DIR}/${PAGE_WORD}.md"
		[ ! -e "${PAGE_FILE}" ] || { echo "File exists: ${PAGE_FILE}" >&2; exit 1; }
		curl -fsSL "https://jaspervdj.be/lorem-markdownum/markdown.txt?p=5" -o "${PAGE_FILE}"
		;;

	*)
		echo "Unknown command: ${COMMAND}" >&2
		echo "Run '$(basename "$0") help' for usage." >&2
		exit 1
		;;
esac
