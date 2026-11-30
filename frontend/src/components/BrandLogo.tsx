import brandIcon from '../../assets/icone-saude-conectada.svg'
import ecgLine from '../../assets/logo-linha-ecg.svg'

/**
 * Logo horizontal da marca (componente "Marca / Logo" do Figma): ícone, "SAÚDE",
 * traço de batimento cardíaco e "CONECTADA". As medidas seguem o Figma (224 × 73 px).
 */
export function BrandLogo({ className = '' }: { className?: string }) {
  return (
    <div role="img" aria-label="Saúde Conectada" className={`flex items-center gap-3.5 ${className}`}>
      <img src={brandIcon} alt="" className="size-16 rounded-2xl shadow-[0_8px_24px_rgb(43_209_191/0.35)]" />
      <div aria-hidden="true" className="relative h-[73px] w-[146px] text-[20.36px] font-bold leading-[30px] text-sc-primary">
        <span className="absolute left-0 top-[6px]">SAÚDE</span>
        <img src={ecgLine} alt="" className="absolute -left-px top-[28px] h-[17px] w-[148px] max-w-none" />
        <span className="absolute left-0 top-[36px]">CONECTADA</span>
      </div>
    </div>
  )
}
