import { TestBed, ComponentFixture } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { describe, it, expect, beforeEach, vi } from 'vitest';
import { of } from 'rxjs';
import { AttributeDictionaryComponent } from './attribute-dictionary.component';
import { CategoryAttributeService } from '../../../core/services/category-attribute.service';
import { NotificationService } from '../../../core/services/notification.service';
import { Attribute, ApiResponse } from '../../../core/models/catalog.model';

describe('AttributeDictionaryComponent', () => {
  let component: AttributeDictionaryComponent;
  let fixture: ComponentFixture<AttributeDictionaryComponent>;
  let attributeService: CategoryAttributeService;
  let notificationService: NotificationService;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [AttributeDictionaryComponent],
      providers: [
        CategoryAttributeService,
        NotificationService,
        provideHttpClient(),
        provideHttpClientTesting(),
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(AttributeDictionaryComponent);
    component = fixture.componentInstance;
    attributeService = TestBed.inject(CategoryAttributeService);
    notificationService = TestBed.inject(NotificationService);
  });

  it('debe crearse correctamente con formulario inicializado', () => {
    expect(component).toBeTruthy();
    expect(component.isModalOpen()).toBe(false);
    expect(component.valuesArray.length).toBe(1);
  });

  it('debe permitir agregar y remover campos de valores dinámicamente', () => {
    component.addValueField();
    expect(component.valuesArray.length).toBe(2);

    component.removeValueField(1);
    expect(component.valuesArray.length).toBe(1);
  });

  it('debe registrar un atributo y recargar el catálogo al enviar datos válidos', () => {
    vi.spyOn(notificationService, 'success').mockResolvedValue({} as any);

    const createdAttribute: Attribute = {
      id: 1,
      name: 'Color',
      values: [{ id: 10, attribute_id: 1, value: 'Rojo' }],
    };

    const createSpy = vi
      .spyOn(attributeService, 'createAttribute')
      .mockReturnValue(of({ data: createdAttribute }));
    const loadSpy = vi
      .spyOn(attributeService, 'loadAttributes')
      .mockReturnValue(of({ data: [createdAttribute] }));

    component.attributeForm.patchValue({
      name: 'Color',
    });
    component.valuesArray.at(0).setValue('Rojo');

    component.onSubmit();

    expect(createSpy).toHaveBeenCalledWith({
      name: 'Color',
      values: ['Rojo'],
    });
    expect(component.isModalOpen()).toBe(false);
    expect(loadSpy).toHaveBeenCalled();
  });

  it('debe confirmar la eliminación y llamar al servicio al aceptar el diálogo', async () => {
    const attrToDelete: Attribute = {
      id: 2,
      name: 'Talla',
      values: [],
    };

    vi.spyOn(notificationService, 'confirm').mockResolvedValue({
      isConfirmed: true,
      isDenied: false,
      isDismissed: false,
    });
    const deleteSpy = vi.spyOn(attributeService, 'deleteAttribute').mockReturnValue(of(void 0));
    const successSpy = vi.spyOn(notificationService, 'success').mockResolvedValue({} as any);

    component.confirmDelete(attrToDelete);

    // Esperar resolución de la promesa del modal confirm
    await Promise.resolve();

    expect(deleteSpy).toHaveBeenCalledWith(2);
  });
});