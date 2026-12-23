; Publisher / contact shown in uninstall registry (Apps & Features)
!macro customInstall
  WriteRegStr SHELL_CONTEXT "${UNINSTALL_REGISTRY_KEY}" "Publisher" "Rafat Mohammed"
  WriteRegStr SHELL_CONTEXT "${UNINSTALL_REGISTRY_KEY}" "Contact" "rafat.wifi@gmail.com"
  WriteRegStr SHELL_CONTEXT "${UNINSTALL_REGISTRY_KEY}" "URLInfoAbout" "mailto:rafat.wifi@gmail.com"
  WriteRegStr SHELL_CONTEXT "${UNINSTALL_REGISTRY_KEY}" "HelpLink" "mailto:rafat.wifi@gmail.com"
!macroend
